<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the last loss test from the site's appliance concluded for a circuit, and when.
 * Loss seen by the NOC poller reaches the carrier's gateway across other carriers; it
 * is only called the circuit's own once a test from the circuit's WAN port agrees.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('circuits', function (Blueprint $table) {
            $table->string('loss_verdict', 16)->nullable();   // carrier | local | unconfirmed | gateway_only | clean
            $table->timestamp('loss_verdict_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('circuits', function (Blueprint $table) {
            $table->dropColumn(['loss_verdict', 'loss_verdict_at']);
        });
    }
};
