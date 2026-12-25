<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * On 2026-09-15 an SD-WAN overlay steered ICMP for every site out of the DIA links,
 * and the monitor read 227 circuits down for about 290 minutes. No circuit was down.
 * Those spans sat in the outage history ever since, so any availability window that
 * held that day overstated downtime for almost the whole fleet.
 *
 * They are moved, not destroyed: each row is kept whole in
 * circuit_alerts_false_positive and down() puts it back.
 *
 * The match is the burst's own signature, measured on the live history: every span
 * opened inside the same six minutes and closed inside the same five. No other span
 * that day fits, and none of the 227 carried a ticket.
 */
return new class extends Migration
{
    private const OPENED = ['2026-09-15 18:53:00', '2026-09-15 19:00:00'];

    private const CLOSED = ['2026-09-15 23:42:00', '2026-09-15 23:48:00'];

    public function up(): void
    {
        Schema::create('circuit_alerts_false_positive', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('circuit_alert_id');
            $table->unsignedBigInteger('circuit_id');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->json('row');                 // the whole original row
            $table->string('reason');
            $table->timestamp('archived_at')->nullable();
        });

        $burst = DB::table('circuit_alerts')
            ->whereBetween('started_at', self::OPENED)->whereBetween('ended_at', self::CLOSED)
            ->whereNull('ticket_number')->get();

        // A real fleet-wide event would not look like this on any other install.
        // Fewer than 50 matching spans is not the burst: leave the history alone.
        if ($burst->count() < 50) {
            return;
        }

        DB::transaction(function () use ($burst) {
            foreach ($burst as $a) {
                DB::table('circuit_alerts_false_positive')->insert([
                    'circuit_alert_id' => $a->id, 'circuit_id' => $a->circuit_id,
                    'started_at' => $a->started_at, 'ended_at' => $a->ended_at,
                    'row' => json_encode($a), 'reason' => '2026-09-15 SD-WAN overlay steered ICMP; no circuit was down',
                    'archived_at' => now(),
                ]);
            }
            DB::table('circuit_alerts')->whereIn('id', $burst->pluck('id'))->delete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('circuit_alerts_false_positive')) {
            foreach (DB::table('circuit_alerts_false_positive')->get() as $a) {
                DB::table('circuit_alerts')->insertOrIgnore((array) json_decode($a->row, true));
            }
            Schema::drop('circuit_alerts_false_positive');
        }
    }
};
