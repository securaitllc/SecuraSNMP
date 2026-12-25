<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When Nodus acted on a verified Lumen reply (timeline note, tasks, answers), so a reply
 * that arrived before that existed, or while it failed, can be caught up exactly once.
 *
 * Backfill: v0.12.40 (the first version that acts on replies) was live on Massey PROD
 * by 2026-12-14 17:30 UTC and no mail arrived between 17:06 and 18:00, so everything
 * received from 17:30 on was already acted on. Everything older than 12 hours is left
 * alone on purpose. What stays NULL — the last 12 hours before 0.12.40 — is caught up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nora_replies', function (Blueprint $table) {
            $table->timestamp('followed_up_at')->nullable()->after('authenticated');
        });

        DB::table('nora_replies')
            ->where(fn ($q) => $q->where('received_at', '<', now()->subHours(12))
                ->orWhere('received_at', '>=', '2026-12-14 17:30:00'))
            ->update(['followed_up_at' => DB::raw('received_at')]);
    }

    public function down(): void
    {
        Schema::table('nora_replies', function (Blueprint $table) {
            $table->dropColumn('followed_up_at');
        });
    }
};
