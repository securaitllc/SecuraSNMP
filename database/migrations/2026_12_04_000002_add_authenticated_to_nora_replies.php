<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether Exchange vouched for the reply as genuine lumen.com mail (DMARC and
     * composite authentication passed). Only such a reply may write a ticket number
     * onto a circuit; keeping the verdict shows why one did or did not.
     */
    public function up(): void
    {
        Schema::table('nora_replies', function (Blueprint $table) {
            $table->boolean('authenticated')->default(false)->after('from_address');
        });
    }

    public function down(): void
    {
        Schema::table('nora_replies', function (Blueprint $table) {
            $table->dropColumn('authenticated');
        });
    }
};
