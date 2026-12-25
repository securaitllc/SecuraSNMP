<?php

use App\Models\IspTask;
use App\Services\Lumen\LumenPotentialTrouble;
use App\Services\Lumen\NoraFollowUp;
use Illuminate\Database\Migrations\Migration;

/**
 * Lumen's "Potential Trouble Detected" notice was read as a request for the site
 * contact and access hours, and a reply to Lumen was drafted (ticket 35969706,
 * 2026-12-24). Lumen does not read replies to that notice. Each open task raised from
 * one becomes what it should have been: check the service, then let the potential
 * ticket expire or convert it in the Lumen portal. The reply draft is removed so it
 * cannot be sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        IspTask::with(['reply', 'circuit.site'])->whereIn('status', ['open', 'claimed'])->where('kind', 'provide_info')->orderBy('id')->get()
            ->each(function (IspTask $t) {
                if (! $t->reply || ! $t->circuit || ! LumenPotentialTrouble::matches($t->reply->subject.' '.$t->reply->body)) {
                    return;
                }
                try {
                    $t->update([
                        'kind' => 'potential_trouble',
                        'title' => 'Lumen detected a possible problem: confirm or let it expire',
                        'detail' => \Illuminate\Support\Str::limit(app(NoraFollowUp::class)->potentialTroubleDetail($t->circuit, $t->reply, $t->ticket_number), 1000, '…'),
                        'draft_subject' => null,
                        'draft_body' => null,
                    ]);
                } catch (\Throwable) {
                    // One task that cannot be reread must not stop the upgrade.
                }
            });
    }

    public function down(): void {}
};
