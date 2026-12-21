<?php

namespace App\Services\Osint;

use Illuminate\Support\Facades\Cache;

/**
 * VirusTotal's free tier allows four lookups a minute for the whole key. One email
 * can name a dozen domains and files, and several people may check at once, so
 * every lookup takes a token first. Out of tokens means "not checked", never "clean".
 */
class VtBudget
{
    public static function take(): bool
    {
        $limit = (int) config('services.virustotal.per_minute', 4);
        $key = 'osint:vt:budget:'.now()->format('YmdHi');
        Cache::add($key, 0, 120);

        return Cache::increment($key) <= $limit;
    }
}
