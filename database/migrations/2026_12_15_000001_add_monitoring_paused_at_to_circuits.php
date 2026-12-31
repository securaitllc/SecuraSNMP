<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('circuits', function (Blueprint $table) {
            // When monitoring was paused. A paused circuit has no measurements after
            // this moment, so reports measure it only up to here.
            $table->timestamp('monitoring_paused_at')->nullable();
        });

        // Circuits already paused: the last check is the closest record of when.
        DB::table('circuits')->where('monitoring_enabled', false)
            ->update(['monitoring_paused_at' => DB::raw('COALESCE(last_checked_at, updated_at)')]);
    }

    public function down(): void
    {
        Schema::table('circuits', function (Blueprint $table) {
            $table->dropColumn('monitoring_paused_at');
        });
    }
};
