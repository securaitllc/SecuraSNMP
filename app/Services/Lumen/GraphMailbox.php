<?php

namespace App\Services\Lumen;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The NOC mailbox through Microsoft Graph, app-only (client credentials).
 *
 * Exchange limits the app registration to this one mailbox (RBAC for Applications,
 * a management scope on its address), so a leaked secret cannot read the rest of the
 * tenant. Nothing here works without that scope: Graph answers 403 and the caller
 * sees it.
 *
 * Sending is draft-then-send rather than sendMail, because sendMail returns nothing.
 * The draft gives back its conversation id and Internet Message-ID before it leaves,
 * and those are what tie NORA's reply to the request.
 */
class GraphMailbox
{
    private const LOGIN = 'https://login.microsoftonline.com';

    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    public static function configured(): bool
    {
        $g = config('nora.graph');

        return filled($g['tenant_id'] ?? null) && filled($g['client_id'] ?? null)
            && filled($g['client_secret'] ?? null) && filled(config('nora.from_address'));
    }

    private function mailbox(): string
    {
        return rawurlencode((string) config('nora.from_address'));
    }

    /** App-only token, cached until five minutes before it expires. */
    private function token(): string
    {
        $g = config('nora.graph');
        $key = 'nora:graph:token:'.sha1($g['tenant_id'].$g['client_id']);

        if ($cached = Cache::get($key)) {
            return $cached;
        }

        $r = Http::asForm()->timeout(15)->post(self::LOGIN.'/'.rawurlencode($g['tenant_id']).'/oauth2/v2.0/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $g['client_id'],
            'client_secret' => $g['client_secret'],
            'scope' => 'https://graph.microsoft.com/.default',
        ]);
        if (! $r->successful() || ! $r->json('access_token')) {
            // The error code only; the response never carries the secret, but keep the
            // message short so nothing else from it lands in a log.
            throw new RuntimeException('Graph sign-in failed: '.($r->json('error') ?: 'HTTP '.$r->status()));
        }

        $token = (string) $r->json('access_token');
        Cache::put($key, $token, max(60, (int) $r->json('expires_in', 3600) - 300));

        return $token;
    }

    private function http()
    {
        return Http::withToken($this->token())->acceptJson()->timeout(20);
    }

    /**
     * Send a plain-text message from the NOC mailbox.
     *
     * @return array{internet_message_id: string, conversation_id: ?string}
     */
    public function send(string $to, string $subject, string $body): array
    {
        $draft = $this->http()->post(self::GRAPH."/users/{$this->mailbox()}/messages", [
            'subject' => $subject,
            'body' => ['contentType' => 'Text', 'content' => $body],
            'toRecipients' => [['emailAddress' => ['address' => $to]]],
        ]);
        if (! $draft->successful() || ! $draft->json('id')) {
            throw new RuntimeException('Graph could not create the message: '.$this->error($draft));
        }

        $sent = $this->http()->post(self::GRAPH."/users/{$this->mailbox()}/messages/".rawurlencode($draft->json('id')).'/send');
        if (! $sent->successful()) {
            throw new RuntimeException('Graph could not send the message: '.$this->error($sent));
        }

        return [
            'internet_message_id' => (string) $draft->json('internetMessageId'),
            'conversation_id' => $draft->json('conversationId'),
        ];
    }

    /**
     * Reply in the thread of a message we received (by its Internet Message-ID). NORA
     * reads a reply to its own email as part of that request; a fresh email is a new
     * request ("reply to your original NORA email conversation").
     *
     * @return array{internet_message_id: string, conversation_id: ?string}
     */
    public function reply(string $internetMessageId, string $body, string $to): array
    {
        // Anyone can stamp any Message-ID on a mail they send us. So: only a message
        // FROM Lumen counts, there must be exactly one, and the reply's recipient is
        // pinned to NORA's address — never the matched mail's From/Reply-To. A forged
        // twin can then at worst make the reply fail, never redirect our site details.
        $found = $this->http()->get(self::GRAPH."/users/{$this->mailbox()}/messages", [
            '$filter' => "internetMessageId eq '".str_replace("'", "''", $internetMessageId)."'",
            '$select' => 'id,from',
            '$top' => 5,
        ]);
        if (! $found->successful()) {
            throw new RuntimeException('Graph could not find the Lumen email to reply to: '.$this->error($found));
        }
        $fromLumen = collect($found->json('value', []))
            ->filter(fn ($m) => preg_match('/@lumen\.com$/i', (string) data_get($m, 'from.emailAddress.address')))->values();
        if ($fromLumen->count() !== 1) {
            throw new RuntimeException('Not replying: expected exactly one Lumen email with that Message-ID, found '.$fromLumen->count().'.');
        }
        $id = (string) $fromLumen[0]['id'];

        $draft = $this->http()->post(self::GRAPH."/users/{$this->mailbox()}/messages/".rawurlencode($id).'/createReply', [
            'comment' => $body,
            'message' => ['toRecipients' => [['emailAddress' => ['address' => $to]]]],
        ]);
        if (! $draft->successful() || ! $draft->json('id')) {
            throw new RuntimeException('Graph could not create the reply: '.$this->error($draft));
        }
        // Read the draft back before it leaves: every recipient on it must be NORA. If
        // Graph kept the original mail's Reply-To or copied anyone in, nothing is sent.
        $others = collect(['toRecipients', 'ccRecipients', 'bccRecipients'])
            ->flatMap(fn ($k) => (array) $draft->json($k, []))
            ->map(fn ($r) => strtolower((string) data_get($r, 'emailAddress.address')))
            ->unique()->reject(fn ($a) => $a === strtolower($to))->values();
        if ($others->isNotEmpty() || ! $draft->json('toRecipients')) {
            throw new RuntimeException('Not replying: the reply draft was not addressed to Lumen only.');
        }
        $sent = $this->http()->post(self::GRAPH."/users/{$this->mailbox()}/messages/".rawurlencode($draft->json('id')).'/send');
        if (! $sent->successful()) {
            throw new RuntimeException('Graph could not send the reply: '.$this->error($sent));
        }

        return [
            'internet_message_id' => (string) $draft->json('internetMessageId'),
            'conversation_id' => $draft->json('conversationId'),
        ];
    }

    /**
     * Inbox messages received at or after $since, oldest first, with plain-text bodies
     * and the threading and authentication headers.
     *
     * Follows @odata.nextLink so the caller sees the whole window. Reading only the first
     * page let a burst of mail fill it, and the next pass started inside the same burst
     * and read the same page again, forever.
     *
     * @return array<int, array<string, mixed>>
     */
    public function inboxSince(CarbonInterface $since, int $pageSize = 50, int $maxPages = 20): array
    {
        $url = self::GRAPH."/users/{$this->mailbox()}/mailFolders/inbox/messages";
        $query = [
            '$filter' => 'receivedDateTime ge '.$since->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            '$orderby' => 'receivedDateTime asc',
            // No body here: it is fetched per message, and only for mail worth reading.
            // The recipients say whether a carrier mail was written to this mailbox.
            '$select' => 'id,subject,from,toRecipients,ccRecipients,receivedDateTime,conversationId,internetMessageId,internetMessageHeaders',
            '$top' => $pageSize,
        ];
        $out = [];

        for ($page = 0; $url && $page < $maxPages; $page++) {
            $r = $this->http()->get($url, $query);
            if (! $r->successful()) {
                throw new RuntimeException('Graph could not read the inbox: '.$this->error($r));
            }
            array_push($out, ...($r->json('value') ?? []));
            // The next link already carries the query. Read the key directly: json() takes
            // a dot path, and would look for "nextLink" inside an "@odata" object.
            $url = ($r->json() ?? [])['@odata.nextLink'] ?? null;
            // The token goes only to Graph, whatever the reply says the next page is.
            if ($url !== null && ! str_starts_with((string) $url, self::GRAPH.'/')) {
                $url = null;
            }
            // null, not []: an empty array replaces the link's own query, which loses
            // the page marker and reads the first page again.
            $query = null;
        }

        return $out;
    }

    /** One message's body as plain text. */
    public function bodyOf(string $id): string
    {
        if ($id === '') {
            return '';
        }
        $r = $this->http()->withHeaders(['Prefer' => 'outlook.body-content-type="text"'])
            ->get(self::GRAPH."/users/{$this->mailbox()}/messages/".rawurlencode($id), ['$select' => 'body']);
        if (! $r->successful()) {
            throw new RuntimeException('Graph could not read the message: '.$this->error($r));
        }

        return (string) $r->json('body.content', '');
    }

    private function error($response): string
    {
        return (string) ($response->json('error.code') ?: 'HTTP '.$response->status());
    }
}
