<?php

use App\Support\ProcessError;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A discovery scan that hit a slow SNMP host stored the raw Process timeout message
 * as its error — the full argv, including the community or v3 auth/priv keys — and
 * the scans API returned it. New failures are redacted at write; this cleans the rows
 * already stored. Irreversible on purpose: the secret must not come back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('discovery_scans')) {
            return;
        }

        DB::table('discovery_scans')
            ->where(fn ($q) => $q->where('error', 'like', '%The process "%')->orWhere('error', 'like', '%The command "%'))
            ->orderBy('id')
            ->each(function ($row) {
                $safe = ProcessError::safe((string) $row->error);
                if ($safe !== $row->error) {
                    DB::table('discovery_scans')->where('id', $row->id)->update(['error' => $safe]);
                }
            });
    }

    public function down(): void
    {
        // Nothing to restore.
    }
};
