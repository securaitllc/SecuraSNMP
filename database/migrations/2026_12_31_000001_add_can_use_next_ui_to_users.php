<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user permission to use the next interface while the released one is the
 * default. A switch, not a role: an admin picks who tries the new look.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'can_use_next_ui')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('can_use_next_ui')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'can_use_next_ui')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('can_use_next_ui');
            });
        }
    }
};
