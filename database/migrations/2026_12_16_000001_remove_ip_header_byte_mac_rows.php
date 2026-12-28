<?php

use App\Services\MacPoller;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Removes the MAC rows that are six bytes of an IPv4 header, not a device
 * (see MacPoller::isHeaderlessIp). The poller no longer stores them; this clears the
 * ones already kept. mac_addresses is a rolling 90-day cache of what the switches
 * report, so there is nothing to restore.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('mac_addresses')
            ->where(fn ($q) => $q->where('mac', 'like', '00:00:%')->orWhere('mac', 'like', '40:00:%'))
            ->orderBy('id')
            ->chunkById(2000, function ($rows) {
                $ids = $rows->filter(fn ($r) => MacPoller::isHeaderlessIp((string) $r->mac))->pluck('id');
                if ($ids->isNotEmpty()) {
                    DB::table('mac_addresses')->whereIn('id', $ids)->delete();
                }
            });
    }

    public function down(): void {}
};
