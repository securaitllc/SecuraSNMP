<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ap_power_readings')) {
            return;
        }
        // What each access point says about its own power, read from the wireless
        // controller. One row per access point, replaced on every read.
        Schema::create('ap_power_readings', function (Blueprint $table) {
            $table->id();
            $table->string('mac', 17)->unique();
            $table->string('name')->nullable()->index();
            $table->string('power_src', 40)->nullable();
            $table->boolean('power_constrained')->nullable();
            $table->unsignedInteger('allocated_mw')->nullable();
            $table->unsignedInteger('requested_mw')->nullable();
            $table->string('switch_name')->nullable();
            $table->string('switch_port', 40)->nullable();
            $table->timestamp('read_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ap_power_readings');
    }
};
