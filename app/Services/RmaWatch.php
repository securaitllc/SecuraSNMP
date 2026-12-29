<?php

namespace App\Services;

use App\Models\Rma;
use App\Models\RmaEvent;
use Carbon\CarbonInterface;

/**
 * The parts of an RMA that get forgotten.
 *
 *   - The failed unit is still on a shelf after the replacement arrived. Vendors
 *     bill for units that do not come back, so this is the one with a cost.
 *   - The RMA has sat in one status too long: no shipment, or a box that arrived
 *     and was never installed.
 *   - The replacement went in and nobody updated the record. Nodus reads serial
 *     numbers from the devices it manages, so it can see that by itself.
 */
class RmaWatch
{
    /** Days an RMA may sit in a status before it counts as stalled. */
    public const STALL_DAYS = [
        'case_opened' => 3, 'rma_approved' => 3, 'replacement_shipped' => 7, 'replacement_received' => 3,
    ];

    /** Days before the return date at which the return starts to show as due. */
    private const RETURN_SOON_DAYS = 3;

    /**
     * What needs a person on this RMA, worst first.
     *
     * @return list<array{kind: string, tone: string, text: string}>
     */
    public static function attention(Rma $rma, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $out = [];
        if (in_array($rma->status, Rma::DONE, true)) {
            return $out;
        }

        if (in_array($rma->status, Rma::RETURN_OWED, true)) {
            $due = self::returnDue($rma);
            if ($due !== null) {
                $days = (int) $now->copy()->startOfDay()->diffInDays($due->copy()->startOfDay(), false);
                if ($days < 0) {
                    $out[] = ['kind' => 'return_overdue', 'tone' => 'error', 'text' => 'The failed unit was due back '.$due->format('M j').' and has not been shipped. The vendor can bill for it.'];
                } elseif ($days <= self::RETURN_SOON_DAYS) {
                    $out[] = ['kind' => 'return_due', 'tone' => 'warning', 'text' => 'Ship the failed unit back by '.$due->format('M j').'.'];
                }
            }
        }

        $limit = self::STALL_DAYS[$rma->status] ?? null;
        if ($limit !== null && $rma->status_changed_at->lte($now->copy()->subDays($limit))) {
            $days = (int) $rma->status_changed_at->diffInDays($now);
            $out[] = ['kind' => 'stalled', 'tone' => 'warning', 'text' => match ($rma->status) {
                'case_opened' => "No RMA number after {$days} days. Chase the vendor case.",
                'rma_approved' => "Approved {$days} days ago and nothing has shipped. Ask the vendor for tracking.",
                'replacement_shipped' => "Shipped {$days} days ago and not marked received. Check the tracking.",
                default => "The replacement arrived {$days} days ago and is not installed.",
            }];
        }

        return $out;
    }

    /** The date the failed unit is due back: the one on the RMA, else counted from arrival. */
    public static function returnDue(Rma $rma): ?CarbonInterface
    {
        if ($rma->return_due_on !== null) {
            return $rma->return_due_on;
        }

        return $rma->received_at?->copy()->addDays(max(1, (int) config('monitoring.rma_return_days', 10)));
    }

    /** Moves an RMA to a status, stamping the step and writing the timeline. */
    public static function move(Rma $rma, string $status, ?int $userId, ?string $userName, ?string $note = null, ?CarbonInterface $now = null): void
    {
        $now ??= now();
        if ($rma->status === $status) {
            return;
        }
        $rma->status = $status;
        $rma->status_changed_at = $now;
        // A new step is a new clock: it may be chased again.
        $rma->stalled_notified_at = null;
        $stamp = ['replacement_received' => 'received_at', 'installed' => 'installed_at', 'return_shipped' => 'return_shipped_at', 'closed' => 'closed_at', 'cancelled' => 'closed_at'][$status] ?? null;
        if ($stamp !== null && $rma->{$stamp} === null) {
            $rma->{$stamp} = $now;
        }
        // Installed without a recorded arrival still means the box arrived.
        if ($status === 'installed' && $rma->received_at === null) {
            $rma->received_at = $now;
        }
        $rma->save();
        RmaEvent::create(['rma_id' => $rma->id, 'user_id' => $userId, 'user_name' => $userName, 'kind' => 'status', 'status' => $status, 'note' => $note, 'created_at' => $now]);
    }

    /** @return array{installed:int, notified:int} */
    public function reconcile(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $installed = 0;
        $notified = 0;

        foreach (Rma::open()->with('device:id,name,serial_number,site_id', 'site:id,name')->get() as $rma) {
            if ($this->installedBySerial($rma, $now)) {
                $installed++;
            }

            $flags = array_column(self::attention($rma, $now), 'text', 'kind');
            $where = $rma->site?->name ? " at {$rma->site->name}" : '';
            $ref = $rma->rma_number ?: ($rma->case_number ?: "#{$rma->id}");
            if (isset($flags['return_overdue']) && $rma->return_notified_at === null) {
                $rma->forceFill(['return_notified_at' => $now])->save();
                AlertNotifier::dispatch('open', 'warning', "RMA {$ref}: the failed {$rma->item} has not been returned", $flags['return_overdue']." Serial {$rma->failed_serial}{$where}.", ['type' => 'rma', 'rma_id' => $rma->id], $rma->device_id, $rma->site_id);
                $notified++;
            }
            if (isset($flags['stalled']) && $rma->stalled_notified_at === null) {
                $rma->forceFill(['stalled_notified_at' => $now])->save();
                AlertNotifier::dispatch('open', 'warning', "RMA {$ref} for {$rma->item} is stalled", $flags['stalled'].$where, ['type' => 'rma', 'rma_id' => $rma->id], $rma->device_id, $rma->site_id);
                $notified++;
            }
        }

        return ['installed' => $installed, 'notified' => $notified];
    }

    /**
     * The device now reports the replacement's serial, or one that is no longer the
     * failed unit's: the swap happened. Only a serial Nodus read from the device
     * counts, and only before the RMA reached "installed".
     */
    private function installedBySerial(Rma $rma, CarbonInterface $now): bool
    {
        if (! in_array($rma->status, ['case_opened', 'rma_approved', 'replacement_shipped', 'replacement_received'], true)) {
            return false;
        }
        $live = self::serial($rma->device?->serial_number);
        if ($live === '') {
            return false;
        }
        $failed = self::serial($rma->failed_serial);
        $replacement = self::serial($rma->replacement_serial);
        $matches = $replacement !== '' && $live === $replacement;
        $changed = $replacement === '' && $failed !== '' && $live !== $failed;
        if (! $matches && ! $changed) {
            return false;
        }
        if ($changed) {
            $rma->replacement_serial = $rma->device->serial_number;
        }
        self::move($rma, 'installed', null, 'Nodus', "{$rma->device->name} now reports serial {$rma->device->serial_number}".($changed ? ', which is not the failed unit.' : ', the replacement.'), $now);

        return true;
    }

    private static function serial(?string $value): string
    {
        return strtoupper(trim((string) $value));
    }
}
