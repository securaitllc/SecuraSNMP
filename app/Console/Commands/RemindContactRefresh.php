<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPollLoop;
use App\Models\SiteContactRefresh;
use App\Models\User;
use App\Services\PushNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Site contacts are refreshed from the company directory once a month, by a person:
 * the directory sits behind a company sign-in Nodus must not hold. This reminds the
 * admins on the first Friday, once, and says nothing in a month already done.
 */
class RemindContactRefresh extends Command
{
    use RunsPollLoop;

    protected $signature = 'contacts:remind {--loop : Run forever, checking every 15 minutes}';

    protected $description = 'Reminds the admins, once a month, to refresh site contacts from the company directory.';

    public function handle(): int
    {
        if (! $this->option('loop')) {
            $this->line($this->remind() ? 'Reminder sent.' : 'Nothing to send.');

            return self::SUCCESS;
        }

        $this->pollForever('contacts', 900, fn () => $this->remind());

        return self::SUCCESS;
    }

    /** Sends the month's reminder when it is due and not yet sent. True when it was sent now. */
    public function remind(?CarbonImmutable $now = null): bool
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone(SiteContactRefresh::ZONE);

        // Working hours only: a reminder is not an alarm, and must not wake anyone.
        if ($now->hour < 9 || $now->hour >= 17) {
            return false;
        }
        if (! SiteContactRefresh::isDue($now) || SiteContactRefresh::remindedThisMonth($now)) {
            return false;
        }

        // The row first: if the push fails the banner on the Sites page still shows,
        // and the admins are not paged again every 15 minutes.
        SiteContactRefresh::create(['kind' => 'reminded']);

        $ids = User::query()->whereIn('role', ['admin', 'super_admin'])
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->pluck('id')->all();
        $last = SiteContactRefresh::lastApplied();
        PushNotifier::toUsers(
            $ids, 'contact_refresh', 'info',
            'Monthly: refresh site contacts from the directory',
            ($last ? 'Last done '.$last->created_at->setTimezone(SiteContactRefresh::ZONE)->format('M j, Y').'. ' : 'Never done in Nodus. ')
                .'Sign in to the company directory, then use Sites, Refresh contacts.',
            ['url' => '/sites', 'alarm_id' => 'contact-refresh-'.$now->format('Y-m')],
        );

        return true;
    }
}
