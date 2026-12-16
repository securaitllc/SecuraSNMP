<?php

use App\Models\IspTask;
use App\Services\Lumen\NoraReplyAnalyzer;
use Illuminate\Database\Migrations\Migration;

/**
 * Close the ISP tasks v0.12.40–41 raised from misread Lumen mail: NORA's feedback
 * footer read as "share information", Lumen's "feel free to contact me" sign-off read
 * as an ask, and every portal notice re-read the ticket's whole Notes History, so a
 * Dec 11 "Please check the RAD onsite for power" (already answered on the portal)
 * came back with each notice.
 *
 * Each open task is checked against its own email under the current rules. It is
 * dismissed, with a note saying why, only when those rules no longer raise it, or when
 * it repeats an older open task for the same ask on the same circuit. Nothing else.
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
                        $why = 'Dismissed automatically: Nodus misread this Lumen email (its sign-off, rating footer or quoted ticket history). Not an ask.';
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
