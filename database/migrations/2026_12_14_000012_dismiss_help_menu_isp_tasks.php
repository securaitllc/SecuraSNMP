<?php

use App\Models\IspTask;
use App\Services\Lumen\NoraReplyAnalyzer;
use Illuminate\Database\Migrations\Migration;

/**
 * Close the tasks raised from NORA's help menu ("Sorry, I am unable to assist with that
 * request. I can assist you with the following operations: ...", #003, 2026-12-14).
 * The menu lists what NORA can do; it asks nothing of us.
 *
 * As before: each open task is checked against its own email under the current rules,
 * and dismissed with a note only when those rules no longer raise it, or when it
 * repeats an older open task for the same ask on the same circuit.
 */
return new class extends Migration
{
    public function up(): void
    {
        $kept = [];
        IspTask::with('reply')->whereIn('status', ['open', 'claimed'])->orderBy('id')->get()
            ->each(function (IspTask $t) use (&$kept) {
                $why = null;
                if ($t->reply) {
                    $found = NoraReplyAnalyzer::analyze((string) $t->reply->body);
                    $raised = $t->kind === 'provide_info'
                        ? ($found['info'] !== [] || $found['questions'] !== [])
                        : in_array($t->kind, array_column($found['tasks'], 'kind'), true);
                    if (! $raised) {
                        $why = 'Dismissed automatically: Nodus read the NORA help menu as a request. NORA did not understand what was sent; it asked for nothing. Not an ask.';
                    }
                }
                $key = $t->circuit_id.'|'.$t->kind.'|'.($t->kind === 'review' ? $t->detail : '');
                if (! $why && isset($kept[$key])) {
                    $why = "Dismissed automatically: repeats task #{$kept[$key]}.";
                }
                if ($why) {
                    $t->update(['status' => 'dismissed', 'done_at' => now(), 'done_by_name' => 'Nodus', 'done_note' => $why]);
                } else {
                    $kept[$key] = $t->id;
                }
            });
    }

    public function down(): void {}
};
