<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the switches see IP packets that arrive with no Ethernet header
 * (MacPoller::isHeaderlessIp). The addresses themselves are noise and are not kept;
 * what is kept is the port, the VLAN and the kind of packet, so the source can be found.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('headerless_packet_sightings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_interface_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('if_index')->default(0);
            $table->string('vlan', 64)->default('');
            $table->string('signature', 11);          // first four octets, e.g. 00:00:40:11
            $table->unsignedBigInteger('addresses')->default(0);
            $table->unsignedInteger('polls')->default(0);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unique(['device_id', 'if_index', 'vlan', 'signature'], 'headerless_sighting_unique');
            $table->index('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('headerless_packet_sightings');
    }
};
