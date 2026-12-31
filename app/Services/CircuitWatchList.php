<?php

namespace App\Services;

use App\Models\Anomaly;
use App\Models\Circuit;
use App\Models\CircuitIspTicket;
use App\Models\Device;
use App\Models\IspTask;
use App\Models\NoraRequest;
use App\Models\Site;
use App\Services\Lumen\NoraTicketStatus;
use App\Support\TunnelAlarm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Circuits worth watching that have NO alarm: the "it's acting up, I asked Lumen to
 * look" case that never reached the dashboard (2026-12-14, circuit 445452025).
 *
 * A circuit is on the list for any of: an operator flagged it; an ISP ticket is on
 * it (open on the ticket trail, under 14 days, not resolved); NORA was asked about it in the last 3 days; Lumen asked us for something on
 * it; its loss history reads degraded; it has an open loss/latency finding (gateway
 * or SD-WAN path). A down circuit (or one with an open circuit alarm) is left off unless flagged: it already has an alarm
 * and the alarm card carries its ticket. Paused circuits are never on it.
 *
 * Silver Peak loss/latency/jitter threshold alarms join as appliance rows: the
 * appliance names a tunnel, not a circuit, so they are not pinned to one.
 */
class CircuitWatchList
{
    private const NORA_DAYS = 3;

    private const TICKET_DAYS = 14;

    private const METRIC = ['loss' => 'Packet loss', 'latency' => 'Latency', 'path_loss' => 'SD-WAN path loss', 'path_latency' => 'SD-WAN path latency'];

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        $reasons = [];   // circuit id => list of reasons
        $add = function (int $id, string $kind, string $text, $at = null) use (&$reasons) {
            $reasons[$id][] = ['kind' => $kind, 'text' => $text, 'at' => $at ? Carbon::parse($at)->toIso8601String() : null];
        };

        $base = Circuit::where('monitoring_enabled', true);

        foreach ((clone $base)->whereNotNull('watched_at')->get(['id', 'watched_at', 'watch_note', 'watched_by_name']) as $c) {
            $add($c->id, 'watched', 'Flagged by '.($c->watched_by_name ?: 'an operator').($c->watch_note ? ': '.$c->watch_note : ''), $c->watched_at);
        }
        // From the ticket trail, not circuits.isp_ticket: that field is set by hand and
        // never cleared, so it outlives the ticket. Open, recent, and not reported
        // resolved by Lumen.
        $tickets = CircuitIspTicket::whereNull('closed_at')->where('opened_at', '>=', now()->subDays(self::TICKET_DAYS))
            ->orderByDesc('opened_at')->get(['circuit_id', 'ticket_number', 'opened_at'])->unique('circuit_id');
        $ticketStatus = NoraTicketStatus::forTickets($tickets->pluck('ticket_number'));
        foreach ($tickets as $t) {
            if ((NoraTicketStatus::lookup($ticketStatus, $t->ticket_number)['stage'] ?? null) === 'resolved') {
                continue;
            }
            $add($t->circuit_id, 'ticket', "ISP ticket {$t->ticket_number} open", $t->opened_at);
        }
        // A request to Lumen is something to watch only while Lumen has not answered it.
        // Once it has, what is left is a ticket or a task, and those are listed on their
        // own; an answered request with neither is finished (#011 and #167 sat here on
        // 2026-12-14 for escalations Lumen had confirmed, on tickets already resolved).
        $nora = NoraRequest::where('sent_at', '>=', now()->subDays(self::NORA_DAYS))
            ->whereNotIn('kind', ['close', 'info_reply', 'portal_reply'])->withCount(['replies' => fn ($q) => $q->where('authenticated', true)])->orderByDesc('sent_at')
            ->get(['id', 'circuit_id', 'kind', 'sent_at', 'sent_by']);
        foreach ($nora->unique('circuit_id') as $r) {
            if ($r->replies_count === 0) {
                $add($r->circuit_id, 'nora', 'Waiting for Lumen to answer: '.str_replace('_', ' ', $r->kind).($r->sent_by ? " (sent by {$r->sent_by})" : ''), $r->sent_at);
            }
        }
        foreach (IspTask::active()->get(['circuit_id', 'title', 'created_at'])->groupBy('circuit_id') as $cid => $tasks) {
            $add((int) $cid, 'task', $tasks->count() === 1 && NoraTicketStatus::mayReadMail() ? 'Lumen asked: '.$tasks->first()->title : ($tasks->count() === 1 ? 'Lumen asked for something' : "Lumen asked for {$tasks->count()} things"), $tasks->min('created_at'));
        }
        // Loss seen from the NOC is on the list only when it is the circuit's own: the
        // site's appliance confirmed it, or there is no appliance to ask.
        $nocOnly = [];
        foreach ((clone $base)->whereNotNull('degraded_since')->get() as $c) {
            match ($c->loss_standing) {
                'direct' => $add($c->id, 'degraded', 'Losing packets on '.((int) $c->loss_polls_pct).'% of recent pings', $c->degraded_since),
                'confirmed' => $add($c->id, 'degraded', 'Packet loss confirmed from the site appliance, out '.$c->wan_interface, $c->degraded_since),
                'local' => $add($c->id, 'degraded', 'Both WANs at the site are losing packets: check our side first', $c->degraded_since),
                default => $nocOnly[$c->id] = true,
            };
        }
        foreach (Anomaly::open()->where('entity_type', 'circuit')->get(['entity_id', 'metric', 'observed', 'baseline', 'detected_at']) as $a) {
            // The same NOC-side loss, raised as an anomaly.
            if ($a->metric === 'loss' && isset($nocOnly[(int) $a->entity_id])) {
                continue;
            }
            $unit = str_ends_with((string) $a->metric, 'latency') ? ' ms' : '%';
            $add((int) $a->entity_id, 'anomaly', (self::METRIC[$a->metric] ?? $a->metric).' '.round((float) $a->observed, 1).$unit.' (normal '.round((float) $a->baseline, 1).$unit.')', $a->detected_at);
        }

        $rows = [];
        if ($reasons !== []) {
            $circuits = (clone $base)->whereIn('id', array_keys($reasons))->with('site:id,name,site_number')
                ->withExists(['alerts as has_open_alarm' => fn ($q) => $q->whereNull('ended_at')])->get();
            $lumen = NoraTicketStatus::forTickets($circuits->pluck('isp_ticket'));
            foreach ($circuits as $c) {
                $why = $reasons[$c->id];
                $flagged = collect($why)->contains('kind', 'watched');
                if (($c->status === 'down' || $c->has_open_alarm) && ! $flagged) {
                    continue;
                }
                $rows[] = [
                    'key' => "circuit-{$c->id}",
                    'kind' => 'circuit',
                    'circuit_id' => $c->id,
                    'site_id' => $c->site_id,
                    'site' => self::siteLabel($c->site),
                    'entity' => trim(($c->isp_name ?? '').' '.$c->circuit_id),
                    'status' => $c->status,
                    'flagged' => $flagged,
                    'watch_note' => $c->watch_note,
                    'reasons' => $why,
                    'ticket' => $c->isp_ticket,
                    'lumen_status' => NoraTicketStatus::lookup($lumen, $c->isp_ticket),
                    'route' => '/circuits?q='.urlencode((string) $c->circuit_id),
                    'latest' => collect($why)->pluck('at')->filter()->max(),
                ];
                $rows[array_key_last($rows)] = self::withNext($rows[array_key_last($rows)]);
            }
        }

        foreach ($this->applianceQuality() as $row) {
            $rows[] = $row;
        }

        // Most evidence first, then the newest.
        usort($rows, fn ($a, $b) => [count($b['reasons']), $b['latest'] ?? ''] <=> [count($a['reasons']), $a['latest'] ?? '']);

        return $rows;
    }

    /**
     * Site name, with its number in front only when the name does not carry it already.
     * Massey names are "#004 Cocoa FL": prefixing again read "#004 #004 Cocoa FL".
     */
    private static function siteLabel(?Site $site): ?string
    {
        if (! $site) {
            return null;
        }
        $n = trim((string) $site->site_number);

        return $n === '' || preg_match('/(?<!\d)'.preg_quote(ltrim($n, '#'), '/').'(?!\d)/', (string) $site->name)
            ? $site->name
            : "#{$n} {$site->name}";
    }

    /**
     * The one thing to do about a row, and whose move it is. First match wins: an
     * unanswered ask from Lumen outranks everything, a problem nobody has reported
     * yet comes before one Lumen already has.
     */
    private static function withNext(array $row): array
    {
        $kinds = array_column($row['reasons'], 'kind');
        $has = fn (string $k) => in_array($k, $kinds, true);
        $measured = $has('anomaly') || $has('degraded');
        [$next, $who, $route] = match (true) {
            $has('task') => ['Lumen is waiting on us: open ISP Tasks and answer.', 'us', '/isp-tasks'],
            $has('ticket') => ['Lumen has the ticket. Nothing to do unless it stalls; then ask NORA for status.', 'lumen', $row['route']],
            $has('nora') => ['Waiting for Lumen NORA to reply to our request.', 'lumen', $row['route']],
            $measured => ['Nobody has reported this yet: open the circuit and ask Lumen NORA to check it.', 'us', $row['route']],
            default => ['Flagged by hand: open the circuit to review. Remove the flag when it is fine.', 'us', $row['route']],
        };

        return ['next' => $next, 'waiting_on' => $who, 'route' => $route] + $row;
    }

    /** Silver Peak tunnel quality alarms (loss / latency / jitter over threshold), one row per appliance. */
    private function applianceQuality(): array
    {
        $rows = [];
        $edges = Device::where('role', 'edgeconnect')
            ->whereHas('alarms', fn ($q) => $q->live())
            ->with(['alarms' => fn ($q) => $q->live(), 'site:id,name,site_number'])->get();
        foreach ($edges as $d) {
            $quality = $d->alarms->filter(fn ($a) => TunnelAlarm::isTunnel((string) $a->alarm_id) && TunnelAlarm::isQuality($a->description));
            if ($quality->isEmpty()) {
                continue;
            }
            $why = $quality->sortByDesc('first_seen_at')->take(5)->map(fn ($a) => [
                'kind' => 'quality',
                'text' => Str::limit(trim((string) $a->description), 140),
                'at' => optional($a->first_seen_at)->toIso8601String(),
            ])->values()->all();
            if ($quality->count() > 5) {
                $why[] = ['kind' => 'quality', 'text' => '+'.($quality->count() - 5).' more tunnel quality alarms', 'at' => null];
            }
            $rows[] = [
                'key' => "device-{$d->id}",
                'kind' => 'appliance',
                'device_id' => $d->id,
                'site_id' => $d->site_id,
                'site' => self::siteLabel($d->site),
                'entity' => $d->name,
                'status' => 'degraded',
                'flagged' => false,
                'reasons' => $why,
                'route' => "/devices/{$d->id}",
                'latest' => collect($why)->pluck('at')->filter()->max(),
                'next' => 'Open the appliance and check its tunnels. If it keeps up, ask Lumen to check the circuit.',
                'waiting_on' => 'us',
            ];
        }

        return $rows;
    }
}
