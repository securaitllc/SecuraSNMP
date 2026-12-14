<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A lookup keeps what it found, and can belong to a case.
 *
 * The log recorded that a lookup happened and its verdict, nothing more — so a case
 * could hold the indicators but not the investigation that produced them. With the
 * full result stored, the case shows each lookup exactly as it looked when it ran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('osint_lookups', function (Blueprint $table) {
            if (! Schema::hasColumn('osint_lookups', 'case_id')) {
                $table->foreignId('case_id')->nullable()->constrained('osint_cases')->nullOnDelete();
            }
            if (! Schema::hasColumn('osint_lookups', 'result')) {
                $table->longText('result')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('osint_lookups', function (Blueprint $table) {
            if (Schema::hasColumn('osint_lookups', 'case_id')) {
                $table->dropConstrainedForeignId('case_id');
            }
            if (Schema::hasColumn('osint_lookups', 'result')) {
                $table->dropColumn('result');
            }
        });
    }
};
