<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPollLoop;
use App\Services\EndpointAlerts;
use App\Services\EndpointProber;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class MonitorEndpoints extends Command
{
    use RunsPollLoop;

    protected $signature = 'endpoints:watch {--once : Run one pass and exit}';

    protected $description = 'Raises alerts for unauthorized and new endpoints, and (when switched on) probes unjudged endpoints and sweeps site LAN ranges.';

    public function handle(EndpointAlerts $alerts): int
    {
        $interval = (int) env('POLL_ENDPOINT_SECONDS', 300);
        $tick = function () use ($alerts): void {
            $r = $alerts->reconcile();
            $this->line("endpoint alerts: {$r['opened']} opened, {$r['resolved']} resolved, {$r['notified']} notifications");

            if (config('endpoints.probe.enabled')) {
                $n = app(EndpointProber::class)->identify(null, null, fn () => $this->beat());
                $this->line("endpoint probe: {$n} probed");
            }

            if (config('endpoints.sweep.enabled')) {
                $last = EndpointProber::lastSweep();
                $due = ! $last || Carbon::parse($last['at'])->lte(now()->subHours((int) config('endpoints.sweep.every_hours', 24)));
                if ($due) {
                    $s = app(EndpointProber::class)->sweep(fn () => $this->beat());
                    $this->line("endpoint sweep: {$s['ranges']} ranges, {$s['answered']} of {$s['addresses']} addresses answered");
                }
            }
        };

        if ($this->option('once')) {
            $tick();

            return self::SUCCESS;
        }

        $this->info("Endpoint watch started, every {$interval}s.");
        $this->pollForever('endpoints', $interval, $tick);

        return self::SUCCESS;
    }
}
