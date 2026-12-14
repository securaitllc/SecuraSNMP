<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user permission to use the email check (paste headers, get a verdict, send it
 * to security). It is a switch, not a role: Help Desk staff keep whatever role they
 * have and gain this one tool, without the rest of the OSINT area.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'can_check_email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('can_check_email')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'can_check_email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('can_check_email');
            });
        }
    }
};
