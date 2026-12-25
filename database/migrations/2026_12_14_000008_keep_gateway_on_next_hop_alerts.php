<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A next-hop alert named its gateway only through the next-hop row. That row is
 * deleted when the appliance stops listing the gateway, so a recovered alert read
 * "Gateway ? unreachable" (#000 Azure-EUS, 2026-12-14). The alert now keeps the
 * address and interface it was raised for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('next_hop_alerts', function (Blueprint $table) {
            $table->string('gateway_ip')->nullable();
            $table->string('gateway_interface')->nullable();
        });

        DB::table('next_hop_alerts')->whereNotNull('device_next_hop_id')->orderBy('id')
            ->select('id', 'device_next_hop_id')->chunkById(500, function ($alerts) {
                $hops = DB::table('device_next_hops')->whereIn('id', $alerts->pluck('device_next_hop_id')->unique())
                    ->get(['id', 'ip_address', 'interface'])->keyBy('id');
                foreach ($alerts as $a) {
                    if ($h = $hops[$a->device_next_hop_id] ?? null) {
                        DB::table('next_hop_alerts')->where('id', $a->id)
                            ->update(['gateway_ip' => $h->ip_address, 'gateway_interface' => $h->interface]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('next_hop_alerts', function (Blueprint $table) {
            $table->dropColumn(['gateway_ip', 'gateway_interface']);
        });
    }
};
