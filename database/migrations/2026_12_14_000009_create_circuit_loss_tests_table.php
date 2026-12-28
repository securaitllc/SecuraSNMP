<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A loss test run on request from the site's SD-WAN appliance: many pings out the
 * circuit's own WAN port, with another WAN at the same site as the control. Kept so the
 * result can be quoted to the carrier and read again later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('circuit_loss_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('circuit_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('device_id')->nullable();
            $table->string('device_name')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->string('requested_by_name')->nullable();
            $table->string('status', 16)->default('running'); // running | done | failed
            $table->unsignedSmallInteger('rounds_done')->default(0);
            $table->unsignedSmallInteger('rounds_total')->default(0);
            $table->json('results')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['circuit_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('circuit_loss_tests');
    }
};
