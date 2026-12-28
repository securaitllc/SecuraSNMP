<?php

use App\Models\IspTask;
use App\Models\NoraReply;
use App\Services\Lumen\NoraFollowUp;
use App\Services\Lumen\NoraReplyAnalyzer;
use Illuminate\Database\Migrations\Migration;

/**
 * v0.12.47: NORA's "we still need the following before we can raise the ticket" list
 * (#004, 445452012, 2026-12-14) was misread — our own echoed details became "send the
 * site contact / circuit ID" and NORA's diagnostic advice became a "read and act"
 * task, while the four real questions raised nothing.
 *
 * 1. Re-check open tasks against the current rules (same pass as 000004).
 * 2. For a verified Lumen reply of the last day that carries such a list, raise the
 *    "Answer Lumen so it opens the ticket" task with its measured draft. Never sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        (require __DIR__.'/2026_12_14_000004_dismiss_misread_isp_tasks.php')->up();

        $followUp = app(NoraFollowUp::class);
        NoraReply::with('request.circuit.site')->where('authenticated', true)
            ->where('received_at', '>=', now()->subDay())->orderBy('received_at')->get()
            ->each(function (NoraReply $r) use ($followUp) {
                $circuit = $r->request?->circuit;
                if (! $circuit) {
                    return;
                }
                $questions = NoraReplyAnalyzer::analyze((string) $r->body)['questions'];
                $answered = IspTask::where('nora_reply_id', $r->id)->where('kind', 'provide_info')->exists();
                if ($questions !== [] && ! $answered) {
                    $followUp->questionsTask($circuit, $r, $r->ticket_number ?: $circuit->isp_ticket, $questions);
                }
            });
    }

    public function down(): void {}
};
