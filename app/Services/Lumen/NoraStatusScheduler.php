<?php

namespace App\Services\Lumen;

use App\Models\Circuit;
use App\Models\NoraRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Asks NORA for the status of an open Lumen ticket every N hours, N being the
 * "automatic status check" set on the circuit's ISP provider (off when unset).
 *
 * Only while it is worth asking: the circuit is still in an outage and carries an
 * ISP ticket. Never during a fleet-wide event (the carrier breaker in NoraGates),
 * because that is our side, and a burst of mail gets the NOC mailbox flagged by
 * NORA. The clock restarts on ANY request for the circuit, so a status the NOC sent
 * by hand is not followed by an automatic one minutes later.
 */
class NoraStatusScheduler
{
    /** At most this many automatic emails per pass. */
    public const PER_PASS = 5;

    public const SENDER = 'Nodus (automatic)';

    public function __construct(private NoraComposer $composer, private NoraSender $sender, private NoraGates $gates) {}

    /** @return int status requests sent */
    public function run(): int
    {
        if (! config('nora.enabled') || ! GraphMailbox::configured()) {
            return 0;
        }

        $circuits = Circuit::with('ispProvider', 'site')
            ->where('monitoring_enabled', true)
            ->whereNotNull('isp_ticket')->where('isp_ticket', '!=', '')
            ->whereHas('ispProvider', fn ($q) => $q->whereNotNull('status_check_hours'))
            ->get()
            ->filter(fn (Circuit $c) => NoraComposer::handles($c)
                && ($c->status === 'down' || $c->alerts()->whereNull('ended_at')->exists()));

        $sent = 0;
        foreach ($circuits as $circuit) {
            if ($sent >= self::PER_PASS) {
                break;
            }
            if (! $this->due($circuit) || $this->gates->evaluate($circuit)['breaker']) {
                continue;
            }
            $mail = $this->composer->compose($circuit, 'status');
            try {
                $this->sender->send($circuit, 'status', $mail['subject'], $mail['body'], $mail['impact'], self::SENDER);
                $sent++;
            } catch (\RuntimeException $e) {
                Log::warning('NORA automatic status request failed', ['circuit_id' => $circuit->id, 'error' => $e->getMessage()]);

                return $sent;   // Graph is refusing; try again next pass, not N times now
            }
        }

        return $sent;
    }

    /** Hours since the last request for this circuit, or since its ticket was recorded. */
    private function due(Circuit $circuit): bool
    {
        $last = collect([
            NoraRequest::where('circuit_id', $circuit->id)->max('sent_at'),
            $circuit->ispTickets()->whereNull('closed_at')->max('opened_at'),
        ])->filter()->map(fn ($t) => Carbon::parse($t))->max();

        return $last === null || $last->copy()->addHours($circuit->ispProvider->status_check_hours)->lte(now());
    }
}
