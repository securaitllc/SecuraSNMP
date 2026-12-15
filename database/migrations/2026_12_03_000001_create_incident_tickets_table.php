<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One MASTER ticket per circuit outage.
 *
 * A WAN failure raises several device alarms, each with its own MSTK ticket: the
 * next-hop, the IP-SLA monitor and the tunnels all trip within seconds. The NOC
 * quotes one number to the ISP, so the earliest alarm's ticket is promoted to master
 * and the rest are marked as its children (device_alarms.master_ticket_number).
 *
 * open_circuit_id is the circuit id while the incident is open and NULL once it
 * closes. Its unique index allows at most one open master per circuit (MySQL and
 * SQLite both let a unique index hold many NULLs), so two concurrent dashboard
 * builds cannot each promote a different master.
 *
 * Only columns are added to device_alarms. Its composite unique index is never
 * touched (see the FK-drop hazard on that table).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('incident_tickets')) {
            Schema::create('incident_tickets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('circuit_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('open_circuit_id')->nullable()->unique();
                $table->string('master_ticket_number', 20)->index();
                $table->timestamp('opened_at');
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('device_alarms', 'master_ticket_number')) {
            Schema::table('device_alarms', function (Blueprint $table) {
                $table->string('master_ticket_number', 20)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('device_alarms', 'master_ticket_number')) {
            Schema::table('device_alarms', function (Blueprint $table) {
                $table->dropIndex(['master_ticket_number']);
                $table->dropColumn('master_ticket_number');
            });
        }
        Schema::dropIfExists('incident_tickets');
    }
};
