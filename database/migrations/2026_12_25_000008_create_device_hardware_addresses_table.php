<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The hardware (MAC) addresses each managed device reports for its own
     * interfaces, read from the device over its SNMP credentials. This is what lets
     * Nodus recognise its own switches, firewalls and appliances among the endpoints
     * a site's switches learn, without taking anyone's word on the wire for it.
     */
    public function up(): void
    {
        Schema::create('device_hardware_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('mac', 17);
            $table->unsignedInteger('if_index')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->unique(['device_id', 'mac']);
            $table->index('mac');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_hardware_addresses');
    }
};
