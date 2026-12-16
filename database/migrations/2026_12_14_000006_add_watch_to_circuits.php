<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An operator's "keep an eye on this circuit", with why, for the dashboard watch list. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('circuits', function (Blueprint $table) {
            $table->timestamp('watched_at')->nullable();
            $table->string('watch_note', 500)->nullable();
            $table->string('watched_by_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('circuits', function (Blueprint $table) {
            $table->dropColumn(['watched_at', 'watch_note', 'watched_by_name']);
        });
    }
};
