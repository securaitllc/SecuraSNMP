<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Mojo Helpdesk ticket a reported email came in on, so security can find the
 * conversation with the person who received it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('osint_cases', 'mojo_ticket')) {
            Schema::table('osint_cases', function (Blueprint $table) {
                $table->string('mojo_ticket', 40)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('osint_cases', 'mojo_ticket')) {
            Schema::table('osint_cases', function (Blueprint $table) {
                $table->dropIndex(['mojo_ticket']);
                $table->dropColumn('mojo_ticket');
            });
        }
    }
};
