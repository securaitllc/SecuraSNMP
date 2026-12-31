<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a role may do beyond, or short of, its usual set. Only the differences are
 * stored: a role with no rows here behaves exactly as the role ladder says.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('role_access')) {
            Schema::create('role_access', function (Blueprint $table) {
                $table->id();
                $table->string('role', 32);
                $table->string('feature', 64);
                $table->boolean('allowed');
                $table->timestamps();
                $table->unique(['role', 'feature']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('role_access');
    }
};
