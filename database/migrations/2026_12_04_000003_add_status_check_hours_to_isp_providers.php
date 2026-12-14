<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How often Nodus asks the carrier for the status of an open ticket while the
     * circuit is still down. Null = never. Per carrier, because each carrier's
     * channel (NORA email today, REST APIs later) tolerates a different cadence.
     */
    public function up(): void
    {
        Schema::table('isp_providers', function (Blueprint $table) {
            $table->unsignedSmallInteger('status_check_hours')->nullable()->after('ticket_url');
        });
    }

    public function down(): void
    {
        Schema::table('isp_providers', function (Blueprint $table) {
            $table->dropColumn('status_check_hours');
        });
    }
};
