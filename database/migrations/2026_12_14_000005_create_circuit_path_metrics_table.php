<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loss and latency measured out each circuit's own WAN port by the site's Silver Peak
 * (CircuitPathChecker). The gateway ping history (circuit_metric_history) cannot see
 * a fault past the carrier's gateway; this can.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('circuit_path_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('circuit_id')->constrained()->cascadeOnDelete();
            $table->timestamp('recorded_at');
            $table->decimal('loss_pct', 5, 2);
            $table->decimal('rtt_ms', 8, 2)->nullable();
            $table->index(['circuit_id', 'recorded_at']);
            $table->index('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('circuit_path_metrics');
    }
};
