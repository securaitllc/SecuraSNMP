<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the site contacts were last brought in line with the company directory, and
 * when the NOC was last reminded to do it. Kept in the database, not the cache: a
 * flushed cache must neither forget a refresh nor send the reminder twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_contact_refreshes', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16)->index();           // applied | reminded
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->unsignedInteger('matched')->default(0);
            $table->unsignedInteger('sites_changed')->default(0);
            $table->unsignedInteger('roles_cleared')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_contact_refreshes');
    }
};
