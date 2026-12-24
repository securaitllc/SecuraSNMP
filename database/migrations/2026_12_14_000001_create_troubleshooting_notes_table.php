<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What someone did while troubleshooting ("rebooted the cable modem", "fiber ONT
 * power-cycled, link back"). Append-only: one row per entry, on a circuit or a
 * device, never edited. site_id is copied from the circuit/device so the site
 * timeline is one indexed read. author_name survives the user being deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('troubleshooting_notes')) {
            return;
        }

        Schema::create('troubleshooting_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('circuit_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_name');
            $table->text('body');
            $table->timestamps();

            $table->index(['circuit_id', 'created_at']);
            $table->index(['device_id', 'created_at']);
            $table->index(['site_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('troubleshooting_notes');
    }
};
