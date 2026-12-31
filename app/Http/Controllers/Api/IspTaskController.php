<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IspTask;
use App\Models\TroubleshootingNote;
use App\Services\Lumen\NoraComposer;
use App\Services\Lumen\NoraFollowUp;
use App\Services\Lumen\NoraSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Tasks Lumen asked of us (see NoraFollowUp). Help Desk and up work them: claim, do
 * the work, close with a note. Closing writes the note on the circuit's timeline and,
 * when asked, tells Lumen in the same words.
 */
class IspTaskController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $done = $request->query('state') === 'done';
        $tasks = IspTask::query()
            ->with(['circuit:id,site_id,isp_name,circuit_id,status,isp_ticket', 'circuit.site:id,name,site_number', 'claimer:id,name',
                // Lumen's email in full, and the request of ours it answers: the card shows both.
                'reply:id,nora_request_id,subject,received_at,from_address,body,authenticated', 'reply.request:id,kind,subject,body,sent_at,sent_by'])
            ->when($done, fn ($q) => $q->whereIn('status', ['done', 'dismissed'])->latest('done_at')->limit(100),
                fn ($q) => $q->active()->oldest())
            ->get();

        // Where an answer to Lumen's ticket update goes, when the email carries its reply link.
        $tasks->each(function (IspTask $t) {
            $link = \App\Services\Lumen\PortalReplyLink::from($t->reply);
            $t->setAttribute('reply_to', $link ? ['to' => $link['to'], 'subject' => $link['subject']] : null);
        });

        return response()->json([
            'data' => $tasks,
            'open' => IspTask::active()->count(),
            'nora_enabled' => (bool) config('nora.enabled'),
            'nora_address' => (string) config('nora.address'),
        ]);
    }

    public function claim(Request $request, IspTask $task): JsonResponse
    {
        abort_unless(in_array($task->status, ['open', 'claimed'], true), 422, 'This task is already closed.');
        $task->update(['status' => 'claimed', 'claimed_by' => $request->user()->id, 'claimed_at' => now()]);

        return response()->json($task->fresh(['claimer:id,name']));
    }

    /** Close a task with what was done. Optionally tell Lumen on the ticket. */
    public function done(Request $request, IspTask $task, NoraComposer $composer, NoraSender $sender): JsonResponse
    {
        abort_unless(in_array($task->status, ['open', 'claimed'], true), 422, 'This task is already closed.');
        $data = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
            'tell_lumen' => ['sometimes', 'boolean'],
        ]);
        $note = trim($data['note']);
        $user = $request->user();

        // The row is locked and its state read again before anything is sent: two
        // clicks, or two people, must not close the task twice or email Lumen twice.
        [$task, $warning] = DB::transaction(function () use ($task, $data, $note, $user, $composer, $sender) {
            $task = IspTask::whereKey($task->id)->lockForUpdate()->first();
            abort_unless($task && in_array($task->status, ['open', 'claimed'], true), 422, 'This task is already closed.');
            $circuit = $task->circuit;

            $warning = null;
            $sentId = null;
            if (! empty($data['tell_lumen'])) {
                // Same gates as NoraController::send: an analyst, sending on, a carrier NORA serves.
                if (! \App\Support\Access::allows($user, 'carrier.send')) {
                    $warning = 'Not sent to Lumen: only an analyst or above can email the carrier.';
                } elseif (! config('nora.enabled')) {
                    $warning = 'Not sent to Lumen: NORA sending is off.';
                } elseif (! $circuit || ! ($task->ticket_number || $circuit->isp_ticket)) {
                    // NORA cannot add a note to nothing: it answers with its help menu (#003, 2026-12-14).
                    $warning = 'Not sent to Lumen: there is no ticket to add this note to.';
                } elseif (! NoraComposer::handles($circuit)) {
                    $warning = 'Not sent: this circuit\'s carrier is not handled by NORA.';
                } else {
                    try {
                        $mail = $composer->compose($circuit, 'add_note', null, "{$task->title}: {$note}");
                        $sentId = $sender->send($circuit, 'add_note', $mail['subject'], $mail['body'], $mail['impact'], $user->name)->id;
                    } catch (\Throwable $e) {
                        // The cause goes to the log. The reply names no server, path or mail-system detail.
                        Log::warning('ISP task: the note could not be sent to Lumen', ['task' => $task->id, 'error' => Str::limit($e->getMessage(), 500)]);
                        $warning = 'Not sent to Lumen: the email could not be sent. The task was still closed.';
                    }
                }
            }

            $task->update([
                'status' => 'done', 'done_by' => $user->id, 'done_by_name' => $user->name, 'done_at' => now(),
                'done_note' => $note, 'sent_request_id' => $sentId ?? $task->sent_request_id,
            ]);
            $this->timeline($task, $user, "Done: {$task->title}\n{$note}".($sentId ? "\n(Told Lumen on the ticket.)" : ''));

            return [$task, $warning];
        });

        return response()->json(['task' => $task->fresh(), 'warning' => $warning]);
    }

    public function dismiss(Request $request, IspTask $task): JsonResponse
    {
        abort_unless(in_array($task->status, ['open', 'claimed'], true), 422, 'This task is already closed.');
        $data = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        $user = $request->user();
        $task->update(['status' => 'dismissed', 'done_by' => $user->id, 'done_by_name' => $user->name, 'done_at' => now(), 'done_note' => trim($data['note'])]);
        $this->timeline($task, $user, "Dismissed: {$task->title}\n".trim($data['note']));

        return response()->json(['task' => $task->fresh()]);
    }

    /** Send the (edited) information draft of a provide_info task to Lumen. */
    public function send(Request $request, IspTask $task, NoraSender $sender): JsonResponse
    {
        // Sending a task's answer is still working that task.
        abort_unless(\App\Support\Access::allows($request->user(), 'isp_tasks'), 403, 'Your role does not have access to this.');
        abort_unless($task->kind === 'provide_info' && in_array($task->status, ['open', 'claimed'], true), 422, 'Only an open information request can be sent.');
        abort_unless(config('nora.enabled'), 422, 'NORA sending is off.');
        abort_unless($task->circuit && NoraComposer::handles($task->circuit), 422, 'This circuit\'s carrier is not handled by NORA.');
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:250'],
            'body' => ['required', 'string', 'max:10000'],
        ]);
        abort_if(str_contains($data['body'], 'PLEASE FILL IN'), 422, 'Fill in every [... PLEASE FILL IN] line before sending.');

        $user = $request->user();
        // One send at a time per task: two clicks, or two people, must not email Lumen
        // twice. The lock expires on its own, so a crashed send cannot strand the task.
        $lock = \Illuminate\Support\Facades\Cache::lock("isp-task-send:{$task->id}", 90);
        abort_unless($lock->get(), 409, 'This task is already being sent.');
        if (! in_array($task->fresh()->status, ['open', 'claimed'], true)) {
            $lock->release();
            abort(422, 'Only an open information request can be sent.');
        }
        try {
            // In the thread of the Lumen email that asked, as NORA requires.
            $req = $sender->send($task->circuit, NoraFollowUp::AUTO_KIND, $data['subject'], $data['body'], 'medium', $user->name, $task->reply);
        } catch (\Throwable $e) {
            $lock->release();

            Log::warning('ISP task: the information could not be sent to Lumen', ['task' => $task->id, 'error' => Str::limit($e->getMessage(), 500)]);

            return response()->json(['message' => 'Lumen did not get it: the email could not be sent. Nothing was changed; try again.'], 502);
        }

        $task->update([
            'status' => 'done', 'done_by' => $user->id, 'done_by_name' => $user->name, 'done_at' => now(),
            'done_note' => 'Sent the requested information to Lumen.', 'sent_request_id' => $req->id,
            'draft_subject' => $data['subject'], 'draft_body' => $data['body'],
        ]);
        $this->timeline($task, $user, "Sent Lumen the information it asked for:\n".Str::limit($data['body'], 1500));
        $lock->release();

        return response()->json(['task' => $task->fresh()]);
    }

    /** Answer a Lumen ticket update through the reply link in that email. */
    public function reply(Request $request, IspTask $task, NoraSender $sender): JsonResponse
    {
        abort_unless(\App\Support\Access::allows($request->user(), 'isp_tasks'), 403, 'Your role does not have access to this.');
        abort_unless(in_array($task->status, ['open', 'claimed'], true), 422, 'Only an open task can be answered.');
        abort_unless(config('nora.enabled'), 422, 'NORA sending is off.');
        $link = \App\Services\Lumen\PortalReplyLink::from($task->reply);
        abort_unless($link && $task->circuit, 422, 'This email has no Lumen reply link. Answer it in the Lumen portal.');
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        $user = $request->user();
        $lock = \Illuminate\Support\Facades\Cache::lock("isp-task-send:{$task->id}", 90);
        abort_unless($lock->get(), 409, 'This task is already being sent.');
        if (! in_array($task->fresh()->status, ['open', 'claimed'], true)) {
            $lock->release();
            abort(422, 'Only an open task can be answered.');
        }
        $text = trim($data['body'])."\n\n{$user->name}\nNetwork Operations";
        $body = ($link['preface'] !== '' ? $link['preface']."\n" : '').$text;
        try {
            $req = $sender->send($task->circuit, 'portal_reply', $link['subject'], $body, 'medium', $user->name, null, $link['to']);
        } catch (\Throwable $e) {
            $lock->release();
            Log::warning('ISP task: the reply could not be sent to Lumen', ['task' => $task->id, 'error' => Str::limit($e->getMessage(), 500)]);

            return response()->json(['message' => 'Lumen did not get it: the email could not be sent. Nothing was changed; try again.'], 502);
        }

        $task->update([
            'status' => 'done', 'done_by' => $user->id, 'done_by_name' => $user->name, 'done_at' => now(),
            'done_note' => 'Replied to Lumen: '.Str::limit(trim($data['body']), 300), 'sent_request_id' => $req->id,
        ]);
        $this->timeline($task, $user, "Replied to Lumen ({$link['to']}):\n".Str::limit(trim($data['body']), 1500));
        $lock->release();

        return response()->json(['task' => $task->fresh()]);
    }

    private function timeline(IspTask $task, $user, string $body): void
    {
        TroubleshootingNote::create([
            'site_id' => $task->circuit?->site_id,
            'circuit_id' => $task->circuit_id,
            'user_id' => $user->id,
            'author_name' => $user->name,
            'body' => Str::limit(($task->ticket_number ? "Ticket {$task->ticket_number} · " : '').$body, 2000, '…'),
            // The task title and the answer sent repeat what the carrier asked.
            'carrier_content' => true,
        ]);
    }
}
