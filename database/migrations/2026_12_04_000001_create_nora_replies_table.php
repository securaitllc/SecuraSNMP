<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Replies to NORA requests, read from the NOC mailbox through Microsoft Graph.
     *
     * Graph threads a reply into the conversation of the message it answers, so the
     * request keeps the conversation id it was sent in. Each reply is kept once
     * (internet_message_id is unique), with the ticket number found in it, so "what
     * did Lumen tell us" is a record next to "what did we tell Lumen".
     */
    public function up(): void
    {
        Schema::table('nora_requests', function (Blueprint $table) {
            $table->string('conversation_id')->nullable()->after('message_id');
            $table->index('conversation_id');
        });

        Schema::create('nora_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nora_request_id')->nullable()->constrained()->nullOnDelete();
            $table->string('internet_message_id')->unique();
            $table->string('conversation_id')->nullable()->index();
            $table->string('from_address')->nullable();
            $table->string('subject')->nullable();
            $table->timestamp('received_at');
            $table->string('ticket_number', 64)->nullable();
            $table->text('body')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nora_replies');
        Schema::table('nora_requests', function (Blueprint $table) {
            $table->dropIndex(['conversation_id']);
            $table->dropColumn('conversation_id');
        });
    }
};
