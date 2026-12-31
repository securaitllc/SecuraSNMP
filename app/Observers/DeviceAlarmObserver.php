<?php

namespace App\Observers;

use App\Services\AlertNotifier;
use Illuminate\Database\Eloquent\Model;

class DeviceAlarmObserver extends AbstractAlertObserver
{
    protected function resolveField(): string
    {
        return 'cleared_at';
    }

    /**
     * device_alarms is unique per (device, alarm_id), so a recurrence REOPENS the old
     * row (cleared_at back to null, fresh ticket) instead of creating one. That is a
     * new occurrence and pages exactly like the first; without this a device's second
     * outage, and every repeat appliance alarm, reached nobody.
     */
    public function updated(Model $alert): void
    {
        if ($alert->wasChanged('cleared_at') && $alert->cleared_at === null && $alert->getOriginal('cleared_at') !== null) {
            $d = $this->describe($alert);
            AlertNotifier::dispatch('open', $d['severity'], $d['open_subject'], $d['body'], $d['context'], $d['device_id'], $d['site_id']);

            return;
        }

        // A person clearing an alarm is not the device recovering. Do not announce
        // RESOLVED while it may still be down (same rule as circuits, tunnels and
        // interfaces). A recovery the poller measures still notifies.
        if ($alert->cleared_manually) {
            return;
        }

        parent::updated($alert);
    }

    protected function describe(Model $alert): array
    {
        $device = $alert->device;

        $severity = $alert->severity === 'critical' ? 'critical' : 'warning';
        $label = strtoupper($severity);
        $ticket = $alert->ticket_number ? " #{$alert->ticket_number}" : '';

        return [
            'severity' => $severity,
            'open_subject' => "{$label} — Alarm{$ticket} {$alert->alarm_id} on {$device?->name}",
            'resolved_subject' => "RESOLVED — Alarm{$ticket} {$alert->alarm_id} cleared on {$device?->name}",
            'body' => "Device: {$device?->name}\nTicket:{$ticket}\nAlarm: {$alert->alarm_id}\n{$alert->description}",
            'device_id' => $device?->id,
            'site_id' => $device?->site_id,
            'context' => ['type' => 'device_alarm', 'device_id' => $device?->id, 'alarm_id' => $alert->alarm_id, 'ticket_number' => $alert->ticket_number],
        ];
    }
}
