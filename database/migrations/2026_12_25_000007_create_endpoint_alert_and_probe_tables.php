<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Endpoint watch, second half: telling somebody, and asking the endpoint what it is.
 *
 * endpoint_alerts is one row per endpoint that is on the network and should not be
 * (marked unauthorized) or has arrived since its site was baselined (new). It is not
 * a device alarm: those come from SNMP on managed devices and carry tickets.
 *
 * endpoint_probes is what an unjudged endpoint answered when Nodus probed it: ping,
 * reverse DNS and a short list of TCP ports. One row per site and address.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('endpoint_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('mac', 17);
            // 'unauthorized' or 'new'. A string, not an enum (SQLite/MySQL divergence).
            $table->string('kind', 16);
            $table->string('vendor')->nullable();
            $table->string('ip', 45)->nullable();
            $table->unsignedBigInteger('device_id')->nullable();
            $table->string('device_name')->nullable();
            $table->string('interface_name')->nullable();
            $table->string('vlan')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['site_id', 'mac', 'kind']);
            $table->index('resolved_at');
        });

        Schema::create('endpoint_probes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('mac', 17);
            $table->string('ip', 45);
            $table->boolean('alive')->default(false);
            $table->float('rtt_ms')->nullable();
            $table->string('hostname')->nullable();
            $table->text('open_ports')->nullable(); // JSON list of port numbers
            $table->timestamp('probed_at');
            $table->timestamps();

            $table->unique(['site_id', 'mac']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('endpoint_probes');
        Schema::dropIfExists('endpoint_alerts');
    }
};
