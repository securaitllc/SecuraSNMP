<?php

namespace App\Services;

use App\Jobs\DeliverAlertNotification;
use App\Mail\AlertMail;
use App\Models\MaintenanceWindow;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use App\Support\WebhookUrl;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Fans an alert open/resolved event out to every enabled notification channel
 * whose minimum severity it meets, unless an active maintenance window covers
 * the affected device or site. Every attempt is recorded in notification_logs.
 */
class AlertNotifier
{
    private const SEVERITY_RANK = ['info' => 0, 'warning' => 1, 'critical' => 2];

    /**
     * Queue an alert notification so delivery happens OFF the polling loop (a slow
     * SMTP/webhook must never block a sweep — see DeliverAlertNotification). In tests
     * the queue is sync, so this still runs inline.
     *
     * @param  'open'|'resolved'  $event
     * @param  'info'|'warning'|'critical'  $severity
     * @param  array<string, mixed>  $context
     */
    public static function dispatch(
        string $event,
        string $severity,
        string $subject,
        string $body,
        array $context = [],
        ?int $deviceId = null,
        ?int $siteId = null,
    ): void {
        try {
            DeliverAlertNotification::dispatch(
                $event, $severity, $subject, $body, $context, $deviceId, $siteId,
            );
        } catch (\Throwable $e) {
            // The queue could not take the job (Redis down or unreachable). This is
            // called from a model observer AFTER the alert row is written, so letting
            // it throw meant the alert existed but its notification was never queued —
            // and the next sweep, finding the alert already open, never tried again.
            // Deliver inline instead: slower for this one poll, but somebody is told.
            report($e);
            self::deliverNow($event, $severity, $subject, $body, $context, $deviceId, $siteId);
        }
    }

    /**
     * The actual fan-out (maintenance suppression + per-channel delivery). Runs in the
     * queue worker via DeliverAlertNotification; kept public so the job can call it.
     *
     * Every attempt is recorded and its error swallowed — delivery must never break the
     * caller. The per-channel log rows are RETURNED so the caller (the queue job) can
     * still see that nobody was reached and decide to retry; without that the job's
     * $tries would be decoration, because handle() would never fail.
     *
     * @param  'open'|'resolved'  $event
     * @param  'info'|'warning'|'critical'  $severity
     * @param  array<string, mixed>  $context
     * @return list<NotificationLog> one row per channel attempted; empty when the event
     *                               was suppressed, no channel matched, or the fan-out
     *                               itself blew up (nothing to retry in any of those).
     */
    public static function deliverNow(
        string $event,
        string $severity,
        string $subject,
        string $body,
        array $context = [],
        ?int $deviceId = null,
        ?int $siteId = null,
        bool $push = true,
    ): array {
        try {
            if (MaintenanceWindow::suppresses($deviceId, $siteId)) {
                NotificationLog::create([
                    'notification_channel_id' => null,
                    'event' => $event,
                    'severity' => $severity,
                    'subject' => $subject,
                    'body' => $body,
                    'status' => 'suppressed',
                    'context' => $context,
                ]);

                return [];
            }

            $threshold = self::SEVERITY_RANK[$severity] ?? 1;

            $channels = NotificationChannel::where('enabled', true)->get()
                ->filter(fn (NotificationChannel $c) => (self::SEVERITY_RANK[$c->min_severity] ?? 1) <= $threshold);

            $logs = [];

            foreach ($channels as $channel) {
                $logs[] = self::deliver($channel, $event, $severity, $subject, $body, $context);
            }

            // Phones that opted in, each against its own threshold. Never logged as
            // a channel: a subscription is personal to a user, not an integration.
            // $push is false on a queue RETRY: the phones were reached on the first
            // attempt, and a retry exists only for the channels that failed.
            if ($push) {
                PushNotifier::fanOut($event, $severity, $subject, $body, $context);
            }

            return $logs;
        } catch (Throwable $e) {
            // Notification delivery must never break the monitoring loop.
            Log::error('AlertNotifier failed: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Apply the UI-managed SMTP settings, then send the branded alert email.
     * Split out so both real alerts and the channel test go through it.
     *
     * @param  array<string, mixed>  $context
     */
    private static function sendEmail(
        NotificationChannel $channel,
        string $event,
        string $severity,
        string $subject,
        string $body,
        array $context,
    ): void {
        MailConfigurator::apply();
        Mail::to($channel->config['email'] ?? '')
            ->send(new AlertMail($event, $severity, $subject, $body, $context));
    }

    /**
     * The payload for a Teams destination.
     *
     * Microsoft retired Office 365 connectors, so a tenant's "Incoming Webhook" URL
     * stops accepting posts and the replacement is a Power Automate workflow or an
     * Azure Function fronting the channel. Those expect the Bot-Framework envelope
     * with an Adaptive Card attachment, NOT the old MessageCard — posting a
     * MessageCard to a workflow gets accepted and then renders as nothing.
     *
     * The two are told apart by the host: only a genuine connector URL keeps the
     * legacy format, so an existing connector that still works is not broken by the
     * change and a new workflow URL needs no extra configuration.
     *
     * @return array<string, mixed>
     */
    private static function teamsPayload(string $url, string $severity, string $subject, string $body): array
    {
        [$facts, $notes] = self::splitBody($body);

        return self::isLegacyConnector($url)
            ? self::teamsMessageCard($severity, $subject, $facts, $notes)
            : self::teamsAdaptiveCard($severity, $subject, $facts, $notes);
    }

    /** A retired-but-maybe-still-alive Office 365 connector endpoint. */
    private static function isLegacyConnector(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return str_ends_with($host, '.webhook.office.com')
            || str_ends_with($host, '.office.com')
            || str_ends_with($host, 'outlook.office365.com');
    }

    /**
     * Body lines "Label: value" become facts; bare lines stay prose.
     *
     * @return array{0: list<array{0: string, 1: string}>, 1: list<string>}
     */
    private static function splitBody(string $body): array
    {
        $facts = [];
        $notes = [];

        foreach (preg_split('/\r?\n/', trim($body)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^([^:]{1,40}):\s*(.+)$/', $line, $m)) {
                $facts[] = [$m[1], $m[2]];
            } else {
                $notes[] = $line;
            }
        }

        return [$facts, $notes];
    }

    /**
     * Bot-Framework envelope + Adaptive Card — what a Power Automate workflow or an
     * Azure Function relaying into Teams expects.
     *
     * @param  list<array{0: string, 1: string}>  $facts
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private static function teamsAdaptiveCard(string $severity, string $subject, array $facts, array $notes): array
    {
        // Adaptive Cards take a named colour, not a hex value.
        $color = ['critical' => 'Attention', 'warning' => 'Warning'][$severity] ?? 'Accent';

        $blocks = [[
            'type' => 'TextBlock',
            'text' => $subject,
            'weight' => 'Bolder',
            'size' => 'Medium',
            'color' => $color,
            'wrap' => true,
        ]];

        if ($facts !== []) {
            $blocks[] = [
                'type' => 'FactSet',
                'facts' => array_map(fn (array $f) => ['title' => $f[0], 'value' => $f[1]], $facts),
            ];
        }

        if ($notes !== []) {
            $blocks[] = ['type' => 'TextBlock', 'text' => implode("\n\n", $notes), 'wrap' => true];
        }

        return [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => $blocks,
                ],
            ]],
        ];
    }

    /**
     * The legacy MessageCard an Office 365 connector understands.
     *
     * @param  list<array{0: string, 1: string}>  $facts
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private static function teamsMessageCard(string $severity, string $subject, array $facts, array $notes): array
    {
        $color = ['critical' => 'D13438', 'warning' => 'D97706'][$severity] ?? '2563EB';

        return [
            '@type' => 'MessageCard',
            '@context' => 'https://schema.org/extensions',
            'summary' => $subject,
            'themeColor' => $color,
            'title' => $subject,
            'text' => implode("\n\n", $notes),
            'sections' => $facts === [] ? [] : [['facts' => array_map(
                fn (array $f) => ['name' => $f[0], 'value' => $f[1]],
                $facts,
            )]],
        ];
    }

    /** Send a canned test message to one channel and return the log row. */
    public static function test(NotificationChannel $channel): NotificationLog
    {
        return self::deliver(
            $channel,
            'open',
            'info',
            'Nodus test notification',
            "This is a test notification from Nodus for channel \"{$channel->name}\".",
            ['type' => 'test'],
        );
    }

    /**
     * POST to an outbound webhook with SSRF protection re-applied at send time.
     * The save-time guard is not enough: DNS can rebind between save and send,
     * and a redirect can bounce the request to an internal address. So we re-vet
     * the URL here and refuse to follow redirects. The vetted address is pinned
     * onto the connection so curl cannot resolve the name a second time to
     * something else.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function postWebhook(string $url, array $payload): void
    {
        $vetted = WebhookUrl::vet($url);

        if ($vetted === null) {
            throw new \RuntimeException('Webhook URL failed the SSRF safety check at send time.');
        }

        [$url, $ip] = $vetted;
        $request = Http::timeout(5)->withoutRedirecting();

        if ($ip !== null) {
            $parts = parse_url($url);
            $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
            $pin = str_contains($ip, ':') ? "[{$ip}]" : $ip;
            $request = $request->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$parts['host']}:{$port}:{$pin}"]]]);
        }

        $request->post($url, $payload)->throw();
    }

    private static function deliver(
        NotificationChannel $channel,
        string $event,
        string $severity,
        string $subject,
        string $body,
        array $context,
    ): NotificationLog {
        $status = 'sent';
        $error = null;

        try {
            match ($channel->type) {
                'email' => self::sendEmail($channel, $event, $severity, $subject, $body, $context),
                'slack' => self::postWebhook($channel->config['webhook_url'] ?? '', ['text' => "*{$subject}*\n{$body}"]),
                'teams' => self::postWebhook(
                    $channel->config['webhook_url'] ?? '',
                    self::teamsPayload($channel->config['webhook_url'] ?? '', $severity, $subject, $body),
                ),
                'webhook' => self::postWebhook($channel->config['url'] ?? '', [
                    'event' => $event,
                    'severity' => $severity,
                    'subject' => $subject,
                    'body' => $body,
                    'context' => $context,
                ]),
                default => throw new \RuntimeException("Unknown channel type {$channel->type}"),
            };
        } catch (Throwable $e) {
            $status = 'failed';
            $error = self::failureReason($e, $channel);
        }

        return NotificationLog::create([
            'notification_channel_id' => $channel->id,
            'event' => $event,
            'severity' => $severity,
            'subject' => $subject,
            'body' => $body,
            'status' => $status,
            'error' => $error,
            'context' => $context,
        ]);
    }

    /**
     * What a failed delivery records. Transport errors quote the destination's reply
     * (body, SMTP banner, host, port); handed back by the channel test, that turned a
     * blind internal probe into a read primitive. So they collapse to a fixed class
     * plus the status code, and only our own errors keep their (redacted) text.
     */
    private static function failureReason(Throwable $e, NotificationChannel $channel): string
    {
        return match (true) {
            $e instanceof RequestException => "delivery failed (HTTP {$e->response->status()})",
            $e instanceof ConnectionException, $e instanceof TransferException => 'connection failed',
            $e instanceof TransportExceptionInterface => 'mail delivery failed',
            default => self::redact($e->getMessage(), $channel),
        };
    }

    /**
     * Strip the credential out of a delivery error before it is written down.
     *
     * For Slack and Teams the webhook URL *is* the secret — anyone holding it can
     * post into the channel. An HTTP client failure quotes the full request URL in
     * its message ("cURL error 28: ... for https://hooks.slack.com/services/T…/B…/xxx"),
     * so a single timeout persisted the secret into notification_logs.error, which
     * the notifications API hands back to anyone who can read the log. A failed send
     * should not be a disclosure.
     *
     * Config values are replaced first (exact match, the common case), then any
     * surviving URL is cut back to scheme://host — a redirect or nested URL can name
     * an endpoint we never stored.
     */
    private static function redact(string $message, NotificationChannel $channel): string
    {
        foreach ((array) $channel->config as $value) {
            if (is_string($value) && strlen($value) >= 8 && str_contains($message, $value)) {
                $message = str_replace($value, '[redacted]', $message);
            }
        }

        return (string) preg_replace_callback(
            '#https?://[^\s\'"<>]+#i',
            fn (array $m) => rtrim((string) preg_replace('#^(https?://[^/?\#]+).*$#i', '$1', $m[0]), '/').'/[redacted]',
            $message,
        );
    }
}
