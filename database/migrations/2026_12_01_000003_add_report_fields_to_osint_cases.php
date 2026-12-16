<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A case opened by the Help Desk's "Send to security" is a report waiting for
 * someone. It stays unread, and keeps alerting, until a security user acknowledges it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('osint_cases', function (Blueprint $table) {
            if (! Schema::hasColumn('osint_cases', 'source')) {
                $table->string('source')->nullable();               // email_check | null (made in the console)
            }
            if (! Schema::hasColumn('osint_cases', 'reported_by')) {
                $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('osint_cases', 'reported_verdict')) {
                $table->string('reported_verdict')->nullable();     // what the reporter was shown
            }
            if (! Schema::hasColumn('osint_cases', 'acknowledged_at')) {
                $table->timestamp('acknowledged_at')->nullable();
                $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('osint_cases', function (Blueprint $table) {
            foreach (['acknowledged_by', 'reported_by'] as $fk) {
                if (Schema::hasColumn('osint_cases', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
            foreach (['source', 'reported_verdict', 'acknowledged_at'] as $col) {
                if (Schema::hasColumn('osint_cases', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
