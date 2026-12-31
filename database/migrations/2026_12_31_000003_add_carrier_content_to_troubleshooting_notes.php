<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('troubleshooting_notes', 'carrier_content')) {
            Schema::table('troubleshooting_notes', function (Blueprint $table) {
                // True when the entry repeats words from the carrier's mail or the
                // work it asked for: shown only with the mail-history option.
                $table->boolean('carrier_content')->default(false);
            });
        }

        // Entries written before the column existed, recognised by who wrote them
        // and by the fixed openings the app gives them.
        DB::table('troubleshooting_notes')->whereNull('user_id')->where('author_name', 'Lumen NORA')->update(['carrier_content' => true]);
        DB::table('troubleshooting_notes')->whereNull('user_id')->where('author_name', 'Nodus')
            ->where('body', 'like', 'Nodus answered Lumen automatically%')->update(['carrier_content' => true]);
        DB::table('troubleshooting_notes')->whereNotNull('circuit_id')->where(function ($q) {
            $q->where('body', 'like', 'Sent Lumen the information it asked for:%')
                ->orWhere('body', 'like', 'Ticket % · Sent Lumen the information it asked for:%')
                ->orWhere('body', 'like', 'Done: %')->orWhere('body', 'like', 'Ticket % · Done: %')
                ->orWhere('body', 'like', 'Dismissed: %')->orWhere('body', 'like', 'Ticket % · Dismissed: %');
        })->update(['carrier_content' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('troubleshooting_notes', 'carrier_content')) {
            Schema::table('troubleshooting_notes', fn (Blueprint $table) => $table->dropColumn('carrier_content'));
        }
    }
};
