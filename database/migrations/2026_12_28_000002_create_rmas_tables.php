<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hardware returns. One row follows a failed unit from the vendor case to the
     * old unit going back; rma_events is what happened to it and who did it.
     */
    public function up(): void
    {
        Schema::create('rmas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('item', 160);
            $table->string('vendor', 64)->nullable();
            $table->string('model', 96)->nullable();
            $table->string('case_number', 64)->nullable();
            $table->string('rma_number', 64)->nullable();
            $table->string('failed_serial', 64)->nullable();
            $table->string('replacement_serial', 64)->nullable();
            $table->text('reason');
            $table->string('status', 24)->default('case_opened');
            $table->string('outbound_carrier', 16)->nullable();
            $table->string('outbound_tracking', 64)->nullable();
            $table->string('return_carrier', 16)->nullable();
            $table->string('return_tracking', 64)->nullable();
            $table->date('return_due_on')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('status_changed_at');
            $table->timestamp('received_at')->nullable();
            $table->timestamp('installed_at')->nullable();
            $table->timestamp('return_shipped_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('stalled_notified_at')->nullable();
            $table->timestamp('return_notified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'status_changed_at']);
        });

        Schema::create('rma_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rma_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name', 120)->nullable();
            $table->string('kind', 16);
            $table->string('status', 24)->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rma_events');
        Schema::dropIfExists('rmas');
    }
};
