<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per directory refresh applied, and one per monthly reminder sent.
 *
 * The refresh is due from the first Friday of each month (NOC local time) until
 * someone applies one in that month.
 */
class SiteContactRefresh extends Model
{
    public const ZONE = 'America/New_York';

    protected $fillable = ['kind', 'user_id', 'user_name', 'matched', 'sites_changed', 'roles_cleared'];

    public static function lastApplied(): ?self
    {
        return self::where('kind', 'applied')->latest('id')->first();
    }

    /** The first Friday of the month `$now` falls in, at the start of that day, NOC time. */
    public static function firstFriday(CarbonInterface $now): CarbonImmutable
    {
        $first = CarbonImmutable::instance($now)->setTimezone(self::ZONE)->startOfMonth();

        return $first->isFriday() ? $first : $first->next(CarbonInterface::FRIDAY);
    }

    /** Due: the first Friday has come and nobody has applied a refresh this month. */
    public static function isDue(?CarbonInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now())->setTimezone(self::ZONE);
        if ($now->lt(self::firstFriday($now))) {
            return false;
        }

        return ! self::where('kind', 'applied')->where('created_at', '>=', $now->startOfMonth()->utc())->exists();
    }

    public static function remindedThisMonth(?CarbonInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now())->setTimezone(self::ZONE);

        return self::where('kind', 'reminded')->where('created_at', '>=', $now->startOfMonth()->utc())->exists();
    }
}
