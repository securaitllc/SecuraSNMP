<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What each switch says about its own Power over Ethernet: one row per power
     * group (a standalone switch has one, a virtual chassis one per member) and one
     * per port. Read from the switch, never written to it.
     */
    public function up(): void
    {
        Schema::create('device_poe_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('group_index');
            $table->unsignedInteger('power_w')->nullable();
            $table->unsignedInteger('consumption_w')->nullable();
            $table->unsignedTinyInteger('oper_status')->nullable();
            $table->unsignedInteger('delivering_ports')->default(0);
            // The most ports this group powered at once the last time it powered any,
            // and how many polls in a row it has powered none since.
            $table->unsignedInteger('last_delivering_ports')->default(0);
            $table->timestamp('last_delivering_at')->nullable();
            $table->unsignedInteger('idle_polls')->default(0);
            $table->timestamp('polled_at');
            $table->unique(['device_id', 'group_index']);
        });

        Schema::create('device_poe_ports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('group_index');
            $table->unsignedInteger('port_index');
            $table->string('interface_name', 64)->nullable();
            $table->boolean('admin_enabled')->nullable();
            $table->unsignedTinyInteger('detection')->nullable();
            $table->unsignedTinyInteger('power_class')->nullable();
            $table->timestamp('polled_at');
            $table->unique(['device_id', 'group_index', 'port_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_poe_ports');
        Schema::dropIfExists('device_poe_groups');
    }
};
