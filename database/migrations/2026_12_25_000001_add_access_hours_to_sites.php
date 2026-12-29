<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the carrier may reach the site. Lumen asks for it on most tickets, and it is
     * the same for every service center, so every site starts with the standard hours;
     * Corporate and the call centers are corrected by hand.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('access_hours', 120)->nullable()->default('8:00 AM to 5:00 PM local time');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('access_hours');
        });
    }
};
