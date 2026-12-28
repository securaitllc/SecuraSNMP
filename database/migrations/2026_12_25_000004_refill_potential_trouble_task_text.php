<?php

use App\Models\IspTask;
use App\Services\Lumen\NoraFollowUp;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;

/**
 * The first potential-trouble tasks were written without Lumen's issue and detection
 * time: the notice has CRLF line ends and the reader expected LF. Open tasks get their
 * text written again from the same email.
 */
return new class extends Migration
{
    public function up(): void
    {
        IspTask::with(['reply', 'circuit.site'])->whereIn('status', ['open', 'claimed'])->where('kind', 'potential_trouble')->orderBy('id')->get()
            ->each(function (IspTask $t) {
                if (! $t->reply || ! $t->circuit) {
                    return;
                }
                try {
                    $t->update(['detail' => Str::limit(app(NoraFollowUp::class)->potentialTroubleDetail($t->circuit, $t->reply, $t->ticket_number), 1000, '…')]);
                } catch (\Throwable) {
                    // One task that cannot be reread must not stop the upgrade.
                }
            });
    }

    public function down(): void {}
};
