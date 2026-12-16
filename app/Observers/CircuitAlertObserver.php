<?php

namespace App\Observers;

use Illuminate\Database\Eloquent\Model;

class CircuitAlertObserver extends AbstractAlertObserver
{
    protected function resolveField(): string
    {
        return 'ended_at';
    }

    /** An operator clearing a circuit outage is not the circuit recovering — don't
     *  announce "restored" while it may still be down (same rule as tunnels and
     *  interfaces). The monitor's measured recovery still notifies. */
    public function updated(Model $alert): void
    {
        if ($alert->cleared_manually) {
            return;
        }

        parent::updated($alert);
    }

    protected function describe(Model $alert): array
    {
        $circuit = $alert->circuit()->with('site')->first();
        $name = $circuit?->circuit_id ?? 'circuit';
        $site = $circuit?->site?->name;

        return [
            'severity' => 'critical',
            'open_subject' => "CRITICAL — Circuit {$name} DOWN".($site ? " at {$site}" : ''),
            'resolved_subject' => "RESOLVED — Circuit {$name} restored".($site ? " at {$site}" : ''),
            'body' => "Site: {$site}\nISP: {$circuit?->isp_name}\nMonitored IP: {$circuit?->monitored_ip}",
            'device_id' => null,
            'site_id' => $circuit?->site_id,
            'context' => ['type' => 'circuit', 'circuit_id' => $circuit?->id],
        ];
    }
}
