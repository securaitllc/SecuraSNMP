<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per OCCURRENCE of a device alarm.
 *
 * device_alarms is unique per (device, alarm_id): a recurrence reopens the same row
 * and overwrites first_seen_at/cleared_at, so the earlier outage vanished from the
 * availability, SLA and alarm-summary reports the moment the device flapped again.
 * The live row stays (the NOC workflow and its FKs depend on it — do NOT drop that
 * unique index); this append-only table is what the reports read.
 *
 * Backfill: each existing alarm row contributes the one occurrence it still holds.
 * A device-down that was cleared by hand while the device is still unreachable stays
 * open — DeviceMonitor closes it at the measured recovery.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('device_alarm_occurrences')) {
            return;
        }

        Schema::create('device_alarm_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_alarm_id')->nullable()->constrained('device_alarms')->nullOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('alarm_id');
            $table->string('severity')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['alarm_id', 'started_at']);
            $table->index(['device_alarm_id', 'ended_at']);
        });

        $now = now();
        DB::table('device_alarms')->whereNotNull('first_seen_at')->orderBy('id')
            ->chunkById(1000, function ($rows) use ($now) {
                DB::table('device_alarm_occurrences')->insert($rows->map(fn ($a) => [
                    'device_alarm_id' => $a->id,
                    'device_id' => $a->device_id,
                    'alarm_id' => $a->alarm_id,
                    'severity' => $a->severity ?? null,
                    'started_at' => $a->first_seen_at,
                    'ended_at' => ($a->alarm_id === 'device-unreachable' && (bool) ($a->cleared_manually ?? false) && (bool) ($a->active_on_device ?? false))
                        ? null
                        : $a->cleared_at,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_alarm_occurrences');
    }
};
