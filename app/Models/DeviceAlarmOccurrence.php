<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One occurrence (outage episode) of a device alarm — the history the reports read.
 *
 * device_alarms keeps ONE row per (device, alarm_id) and reopens it on a recurrence,
 * overwriting first_seen_at/cleared_at. Reading spans from that row meant a device's
 * second outage erased its first from availability/SLA. Each occurrence lands here.
 *
 * A device-down ends at the MEASURED recovery, not at an analyst's clear: a clear while
 * the device still fails ICMP is workflow, and the outage runs on until it answers.
 */
class DeviceAlarmOccurrence extends Model
{
    protected $fillable = ['device_alarm_id', 'device_id', 'alarm_id', 'severity', 'started_at', 'ended_at'];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** For query-builder writes, which fire no model events. */
    public static function trackIds(array $alarmIds): void
    {
        DeviceAlarm::whereIn('id', $alarmIds)->get()->each(fn (DeviceAlarm $a) => self::track($a, force: true));
    }

    /** Bring the occurrence history in line with the alarm row just saved. */
    public static function track(DeviceAlarm $alarm, bool $force = false): void
    {
        if ($alarm->first_seen_at === null) {
            return;
        }
        // Most saves only bump the row (a log line refreshing updated_at, a description
        // tweak). Nothing about the occurrence changed, so do not touch the history.
        if (! $force && ! $alarm->wasRecentlyCreated
            && ! $alarm->wasChanged(['cleared_at', 'active_on_device', 'severity', 'first_seen_at', 'cleared_manually'])) {
            return;
        }

        $ongoing = $alarm->cleared_at === null || $alarm->marksDeviceDown();
        $current = self::where('device_alarm_id', $alarm->id)->whereNull('ended_at')->latest('id')->first();

        if ($ongoing) {
            if ($current === null) {
                self::create([
                    'device_alarm_id' => $alarm->id,
                    'device_id' => $alarm->device_id,
                    'alarm_id' => $alarm->alarm_id,
                    'severity' => $alarm->severity,
                    'started_at' => $alarm->first_seen_at,
                ]);
            } elseif ($current->severity !== $alarm->severity) {
                $current->update(['severity' => $alarm->severity]);
            }

            return;
        }

        // A hand-cleared device-down that just stopped failing ICMP ends NOW (the
        // measured recovery), not back at the click.
        $end = $alarm->cleared_at;
        if ($alarm->alarm_id === DeviceAlarm::UNREACHABLE
            && $alarm->wasChanged('active_on_device') && ! $alarm->wasChanged('cleared_at')) {
            $end = now();
        }

        if ($current !== null) {
            $current->update(['ended_at' => $end->lessThan($current->started_at) ? $current->started_at : $end]);

            return;
        }

        // A row created already closed (imported/historical) still happened once.
        if (! self::where('device_alarm_id', $alarm->id)->exists()) {
            self::create([
                'device_alarm_id' => $alarm->id,
                'device_id' => $alarm->device_id,
                'alarm_id' => $alarm->alarm_id,
                'severity' => $alarm->severity,
                'started_at' => $alarm->first_seen_at,
                'ended_at' => $end,
            ]);
        }
    }
}
