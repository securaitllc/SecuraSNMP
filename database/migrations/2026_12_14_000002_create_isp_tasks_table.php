<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work Lumen asked us to do, read off a verified NORA reply: reboot the modem, check
 * power, give the technician access, send information Nodus did not have on file.
 * Help Desk and Admin claim and close them; closing writes a note on the circuit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('isp_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('circuit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('nora_reply_id')->nullable()->constrained('nora_replies')->nullOnDelete();
            $table->string('ticket_number', 64)->nullable();
            // Plain strings + in: validation, never enum (SQLite/MySQL divergence).
            $table->string('kind', 32);
            $table->string('title');
            $table->text('detail')->nullable();          // Lumen's own sentence
            $table->string('status', 16)->default('open'); // open | claimed | done | dismissed
            $table->string('draft_subject')->nullable();
            $table->text('draft_body')->nullable();
            $table->foreignId('claimed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('done_by_name')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->text('done_note')->nullable();
            $table->unsignedBigInteger('sent_request_id')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['circuit_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('isp_tasks');
    }
};
