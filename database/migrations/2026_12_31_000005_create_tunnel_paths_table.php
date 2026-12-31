<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tunnel_paths')) {
            return;
        }
        // The appliance's per-WAN tunnels: one to each hub over each circuit. The
        // bonded overlay tunnel stays up while any one of these is up, so these are
        // what show which circuit stopped carrying tunnels.
        Schema::create('tunnel_paths', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('name', 191);
            $table->string('peer')->nullable();
            $table->string('local_ip', 45)->nullable();
            $table->string('status', 8);
            $table->timestamp('last_checked_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['device_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tunnel_paths');
    }
};
