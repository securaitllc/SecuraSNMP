<?php

namespace App\Services\Lumen;

use App\Models\Circuit;
use App\Models\IspTask;
use App\Models\NoraReply;
use App\Models\NoraRequest;
use App\Models\TroubleshootingNote;
use App\Models\User;
use App\Services\PushNotifier;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * What happens after a verified Lumen reply lands on a circuit:
 *
 *   1. it goes on the circuit's troubleshooting timeline, so the ticket history reads
 *      in one place (Lumen's status, and what we did about it);
 *   2. anything Lumen asks us to DO becomes a task for Help Desk and Admin, pushed to
 *      their phones;
 *   3. information Lumen asks for is answered: on its own when every fact is on file
 *      (the user chose auto-send for that), otherwise as a draft on a task.
 *
 * Only ever called for mail NoraInboxReader verified as Lumen (DMARC + compauth). A
 * forged mail must not be able to make Nodus email the carrier or page the NOC.
 */
class NoraFollowUp
{
    public const AUTHOR = 'Lumen NORA';

    public const AUTO_KIND = 'info_reply';

    public function __construct(private NoraSender $sender) {}

    /** @param  bool  $mayAnswer  false = never email Lumen on our own (catch-up of old mail) */
    public function handle(NoraReply $reply, Circuit $circuit, bool $mayAnswer = true): void
    {
        $circuit->loadMissing('site');
        $ticket = $reply->ticket_number ?: $circuit->isp_ticket;

        if (LumenPotentialTrouble::matches($reply->subject.' '.$reply->body)) {
            $this->potentialTrouble($circuit, $reply, $ticket);

            return;
        }

        $this->note($circuit, $this->timelineText($reply, $ticket));

        $found = NoraReplyAnalyzer::analyze((string) $reply->body);
        $created = [];
        foreach ($found['tasks'] as $t) {
            $created[] = $this->task($circuit, $reply, $ticket, $t['kind'], $t['sentence']);
        }

        if ($found['info'] !== []) {
            $task = $this->answer($circuit, $reply, $ticket, $found['info'], $mayAnswer);
            if ($task) {
                $created[] = $task;
            }
        }
        if ($found['questions'] !== []) {
            $created[] = $this->questionsTask($circuit, $reply, $ticket, $found['questions']);
        }

        $created = array_filter($created);
        if ($created !== []) {
            $this->alert($circuit, $created);
        }
    }

    /**
     * Lumen's monitoring opened a potential ticket. One task: check the service, then
     * either leave it to expire or convert it in the portal. Never an email back:
     * Lumen does not read replies to this notice. See LumenPotentialTrouble.
     */
    private function potentialTrouble(Circuit $circuit, NoraReply $reply, ?string $ticket): void
    {
        $task = $this->task($circuit, $reply, $ticket, 'potential_trouble', $this->potentialTroubleDetail($circuit, $reply, $ticket), [
            'title' => 'Lumen detected a possible problem: confirm or let it expire',
        ]);
        if (! $task) {
            return; // Lumen repeated a notice that already has an open task.
        }

        $t = LumenPotentialTrouble::parse((string) $reply->body);
        $this->note($circuit, 'Lumen detected a possible problem'.($ticket ? " · potential ticket {$ticket}" : '')
            .($t['issue'] ? "\nIssue: {$t['issue']}" : '').($t['detected'] ? "\nDetected: {$t['detected']}" : '')
            ."\nNot a trouble ticket yet: it closes after 72 hours unless it is converted in the Lumen portal.");
        $this->alert($circuit, [$task]);
    }

    /** What Lumen saw, what Nodus recorded, and the two ways out, as the task's text. */
    public function potentialTroubleDetail(Circuit $circuit, NoraReply $reply, ?string $ticket): string
    {
        $circuit->loadMissing('site');
        $t = LumenPotentialTrouble::parse((string) $reply->body);
        $lines = ['Lumen detected: '.($t['issue'] ?? 'a possible problem').($t['detected'] ? ' at '.$t['detected'] : '').($ticket ? " (potential ticket {$ticket})." : '.')];
        $lines[] = 'Nodus: '.$this->measuredAround($circuit, $reply);
        $lines[] = 'If the service is fine: press Dismiss. Lumen closes the potential ticket by itself after 72 hours.';
        $lines[] = 'If the service is affected: convert it to a trouble ticket in the Lumen portal'.($t['link'] ? ': '.$t['link'] : '.').' Then press Done.';
        $lines[] = 'The portal asks for a contact and access hours: '
            .($this->contactLine($circuit->site) ?? 'Site contact: not on file').'. '
            .'Site access hours: '.(filled($circuit->site?->access_hours) ? $circuit->site->access_hours : 'not on file').'.';
        $lines[] = 'Do not answer by email: Lumen does not read replies to this notice.';

        return implode("\n", $lines);
    }

    /**
     * What Nodus recorded on the circuit around the time the notice arrived. Says only
     * what was recorded: "no outage recorded" is not a statement that the line was fine.
     */
    private function measuredAround(Circuit $circuit, NoraReply $reply): string
    {
        $at = $reply->received_at ?? now();
        $open = $circuit->alerts()->whereNull('ended_at')->oldest('started_at')->first();
        $since = $open?->started_at ? ' since '.$open->started_at->timezone(\App\Support\OpsTime::zone())->format('M j, g:i A T') : '';
        if ($circuit->status === 'down') {
            return "the circuit is down now{$since}.";
        }
        if ($open) {
            return "an outage alert is open on this circuit{$since}.";
        }
        $near = $circuit->alerts()->whereNotNull('ended_at')
            ->where('started_at', '<=', $at->copy()->addMinutes(30))->where('ended_at', '>=', $at->copy()->subMinutes(60))
            ->latest('started_at')->first();
        if ($near) {
            $zone = \App\Support\OpsTime::zone();

            return 'recorded the circuit down from '.$near->started_at->timezone($zone)->format('M j, g:i A').' to '.$near->ended_at->timezone($zone)->format('g:i A T').'. It is not down now.';
        }
        if ($circuit->monitoring_enabled === false) {
            return 'this circuit is paused, so nothing was measured.';
        }

        return 'no outage recorded on this circuit around that time, and it is not down now.';
    }

    /** Lumen's reply, as one timeline entry: the status block when there is one. */
    private function timelineText(NoraReply $reply, ?string $ticket): string
    {
        $head = 'Lumen update'.($ticket ? " · ticket {$ticket}" : '');
        $s = NoraStatusParser::parse((string) $reply->body);
        if ($s) {
            $lines = [$head, 'Status: '.$s['status']];
            if ($s['escalation'] || $s['team']) {
                $lines[] = trim(($s['escalation'] ? 'Escalation: '.$s['escalation'] : '').($s['escalation'] && $s['team'] ? ' · ' : '').($s['team'] ? 'Team: '.$s['team'] : ''));
            }
            if ($s['activity']) {
                $lines[] = 'Latest: '.$s['activity'];
            }
            if ($s['next_action']) {
                $lines[] = 'Next: '.$s['next_action'];
            }

            return Str::limit(implode("\n", $lines), 2000, '…');
        }

        // Not a status block: what Lumen wrote, without the quoted history.
        $body = NoraText::clean((string) $reply->body);

        return Str::limit($head."\n".trim($body), 2000, '…');
    }

    /**
     * NORA's "we still need the following before we can raise the ticket" list, as a
     * task holding a reply that answers each question. What Nodus measured is filled
     * in (local equipment, duration, pattern); anything that needs a person's word
     * (may Lumen run intrusive tests, and when) is left as PLEASE FILL IN, so it is
     * never auto-sent. Sending replies IN NORA'S THREAD, as NORA asks.
     *
     * @param  list<string>  $questions
     */
    public function questionsTask(Circuit $circuit, NoraReply $reply, ?string $ticket, array $questions): ?IspTask
    {
        $facts = new NoraLossFacts;
        $lines = ['Hello Lumen NORA,', '', 'Answers to the questions on our repair ticket request for circuit '.$circuit->circuit_id.':', ''];
        foreach (array_values($questions) as $i => $q) {
            $plain = trim((string) preg_replace('/\s*[\[(][^\])]*[\])]\s*$/', '', $q));
            $answer = match (true) {
                (bool) preg_match('/local equipment|validated/i', $q) => $facts->localEquipment($circuit),
                (bool) preg_match('/intrusive/i', $q) => $facts->intrusiveTesting($circuit),
                (bool) preg_match('/how long|typically last|duration/i', $q) => $facts->duration($circuit),
                (bool) preg_match('/pattern|time of day|when it occurs/i', $q) => $facts->pattern($circuit),
                default => null,
            } ?? '[PLEASE FILL IN'.(preg_match('/\[([^\]]+)\]/', $q, $hint) ? ': '.$hint[1] : '').']';
            $lines[] = ($i + 1).'. '.$plain;
            $lines[] = '   '.$answer;
        }
        $lines[] = '';
        $lines[] = 'Please go ahead and open the repair ticket.';
        $lines[] = '';
        $lines[] = 'NOC contact: '.config('nora.from_name').' <'.config('nora.from_address').'>';

        return $this->task($circuit, $reply, $ticket, 'provide_info', 'Lumen will not open the ticket until we answer: '.implode(' / ', array_map(fn ($q) => trim((string) preg_replace('/\s*[\[(][^\])]*[\])]\s*$/', '', $q)), $questions)), [
            'title' => 'Answer Lumen so it opens the ticket',
            'draft_subject' => 'RE: '.($reply->subject ?: 'Repair ticket request — '.$circuit->circuit_id),
            'draft_body' => implode("\n", $lines),
        ]);
    }

    private function task(Circuit $circuit, NoraReply $reply, ?string $ticket, string $kind, string $sentence, array $extra = []): ?IspTask
    {
        // Lumen repeats itself (every status reply restates the ask): one open task per
        // ask per circuit. A "read and act" task is per sentence, since each says something else.
        $open = IspTask::active()->where('circuit_id', $circuit->id)->where('kind', $kind)
            ->when($kind === 'review', fn ($q) => $q->where('detail', Str::limit($sentence, 1000, '…')))
            ->first();
        if ($open) {
            return null;
        }

        return IspTask::create(array_merge([
            'circuit_id' => $circuit->id,
            'nora_reply_id' => $reply->id,
            'ticket_number' => $ticket,
            'kind' => $kind,
            'title' => NoraReplyAnalyzer::TASK_TITLES[$kind] ?? 'Lumen asked for something',
            'detail' => Str::limit($sentence, 1000, '…'),
            'status' => 'open',
        ], $extra));
    }

    /**
     * Answer an information request: send it when every fact is on file and auto-answer
     * is allowed, else leave a task holding the draft for a person to finish and send.
     *
     * @param  list<string>  $asked
     */
    private function answer(Circuit $circuit, NoraReply $reply, ?string $ticket, array $asked, bool $mayAnswer = true): ?IspTask
    {
        $facts = $this->facts($circuit, $asked);
        $missing = array_values(array_diff($asked, array_keys($facts)));
        [$subject, $body] = $this->draft($circuit, $ticket, $facts, $missing);

        if ($missing === [] && $mayAnswer && $this->mayAutoAnswer($circuit)) {
            try {
                $req = $this->sender->send($circuit, self::AUTO_KIND, $subject, $body, 'medium', 'Nodus (automatic)', $reply);
                $this->note($circuit, "Nodus answered Lumen automatically (ticket {$ticket}):\n".implode("\n", $facts), $req);

                return null;
            } catch (\Throwable $e) {
                Log::warning('NORA auto-answer failed; left as a task', ['circuit' => $circuit->id, 'error' => $e->getMessage()]);
            }
        }

        $sentence = 'Lumen asked for: '.implode(', ', array_map(fn ($k) => self::INFO_LABEL[$k] ?? $k, $asked)).'.';

        return $this->task($circuit, $reply, $ticket, 'provide_info', $sentence, ['draft_subject' => $subject, 'draft_body' => $body]);
    }

    private const INFO_LABEL = [
        'address' => 'site address', 'contact' => 'site contact', 'account' => 'account number',
        'circuit' => 'circuit ID', 'hours' => 'site access hours', 'other_info' => 'other information (read the email)',
    ];

    /**
     * The requested facts Nodus actually has, as "Label: value" lines.
     *
     * @param  list<string>  $asked
     * @return array<string, string>
     */
    private function facts(Circuit $circuit, array $asked): array
    {
        $site = $circuit->site;
        $out = [];
        foreach ($asked as $k) {
            $v = match ($k) {
                'address' => filled($site?->address) ? 'Site address: '.$site->address : null,
                'contact' => $this->contactLine($site),
                'account' => filled($circuit->account_number) ? 'Account number: '.$circuit->account_number : null,
                'circuit' => filled($circuit->circuit_id) ? 'Circuit ID: '.$circuit->circuit_id : null,
                'hours' => filled($site?->access_hours) ? 'Site access hours: '.$site->access_hours : null,
                default => null,
            };
            if ($v !== null) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    private function contactLine($site): ?string
    {
        if (! $site) {
            return null;
        }
        $people = collect([
            ['Office manager', $site->om_name, $site->om_phone, $site->om_ext],
            ['General manager', $site->gm_name, $site->gm_phone, $site->gm_ext],
            ['Service manager', $site->sm_name, $site->sm_phone, $site->sm_ext],
        ])->filter(fn ($p) => filled($p[1]) && filled($p[2]))
            ->map(fn ($p) => "{$p[0]} {$p[1]}, {$p[2]}".(filled($p[3]) ? " ext {$p[3]}" : ''));
        if (filled($site->main_phone)) {
            $people->push('Main line '.$site->main_phone);
        }

        return $people->isEmpty() ? null : 'Site contact: '.$people->implode('; ');
    }

    /** @return array{0: string, 1: string} */
    private function draft(Circuit $circuit, ?string $ticket, array $facts, array $missing): array
    {
        $subject = 'Requested information — '.($ticket ? "ticket {$ticket} — " : '').$circuit->circuit_id;
        $lines = ['Hello Lumen NORA,', '', 'Here is the information you asked for'.($ticket ? " on ticket {$ticket}" : '').'.', ''];
        $lines[] = 'Circuit ID: '.$circuit->circuit_id;
        if ($ticket) {
            $lines[] = 'Ticket number: '.$ticket;
        }
        $lines[] = 'Site: '.NoraComposer::siteLabel($circuit);
        foreach ($facts as $k => $line) {
            if ($k !== 'circuit') {
                $lines[] = $line;
            }
        }
        foreach ($missing as $k) {
            $lines[] = '['.ucfirst(self::INFO_LABEL[$k] ?? $k).': PLEASE FILL IN]';
        }
        $lines[] = '';
        $lines[] = 'NOC contact: '.config('nora.from_name').' <'.config('nora.from_address').'>';

        return [$subject, implode("\n", $lines)];
    }

    private function mayAutoAnswer(Circuit $circuit): bool
    {
        if (! config('nora.enabled') || ! config('nora.auto_answer') || ! NoraComposer::handles($circuit)) {
            return false;
        }
        $sentToday = NoraRequest::where('circuit_id', $circuit->id)->where('kind', self::AUTO_KIND)
            ->where('sent_at', '>=', now()->subDay())->count();

        return $sentToday < max(0, (int) config('nora.auto_answer_daily_cap'));
    }

    private function note(Circuit $circuit, string $body, ?NoraRequest $req = null): void
    {
        TroubleshootingNote::create([
            'site_id' => $circuit->site_id,
            'circuit_id' => $circuit->id,
            'user_id' => null,
            'author_name' => $req ? 'Nodus' : self::AUTHOR,
            'body' => Str::limit($body, 2000, '…'),
        ]);
    }

    /** @param list<IspTask> $tasks */
    private function alert(Circuit $circuit, array $tasks): void
    {
        // Everyone who may work an ISP task: help desk and every rank above it. Taken
        // from the role ladder, so a role added between them is not left out.
        $roles = array_keys(array_filter(\App\Support\Roles::RANK, fn (int $rank) => $rank >= \App\Support\Roles::rank('helpdesk')));
        // A role the ISP tasks were taken from is not told about them either.
        $ids = User::query()->whereIn('role', $roles)
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->get()->filter(fn (User $u) => \App\Support\Access::allows($u, 'isp_tasks'))
            ->pluck('id')->all();
        $site = NoraComposer::siteLabel($circuit);
        $first = $tasks[0];
        $more = count($tasks) > 1 ? ' (+'.(count($tasks) - 1).' more)' : '';
        try {
            PushNotifier::toUsers($ids, 'isp_task', 'warning', "Lumen task: {$first->title}{$more}", "{$site} · {$circuit->circuit_id}\n".Str::limit((string) $first->detail, 160), ['url' => '/isp-tasks', 'alarm_id' => 'isp-task-'.$first->id]);
        } catch (\Throwable $e) {
            Log::warning('ISP task push failed', ['error' => $e->getMessage()]);
        }
    }
}
