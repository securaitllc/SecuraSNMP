<?php

use App\Models\NoraReply;
use App\Services\Lumen\NoraInboxReader;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lumen's own notices (ticket updated, ticket closed, potential trouble) answer no
     * request of ours, so the mailbox listed them as "Unmatched" although Nodus knew
     * the circuit each one was about. The circuit is now kept on the reply.
     */
    public function up(): void
    {
        Schema::table('nora_replies', function (Blueprint $table) {
            $table->unsignedBigInteger('circuit_id')->nullable()->index();
        });

        // Mail already stored: the same rules a new mail is matched by. Verified mail only.
        $reader = app(NoraInboxReader::class);
        NoraReply::whereNull('nora_request_id')->where('authenticated', true)->orderBy('id')->get()
            ->each(function (NoraReply $r) use ($reader) {
                try {
                    $circuit = $reader->circuitFor(null, $r->subject.' '.$r->body, $r->ticket_number);
                    if ($circuit) {
                        $r->forceFill(['circuit_id' => $circuit->id])->save();
                    }
                } catch (\Throwable) {
                    // One unreadable mail must not stop the upgrade.
                }
            });
    }

    public function down(): void
    {
        Schema::table('nora_replies', function (Blueprint $table) {
            $table->dropColumn('circuit_id');
        });
    }
};
