<?php

namespace App\Jobs;

use App\Services\EndpointProber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** An operator asked for one site's unjudged endpoints to be probed now. */
class ProbeSiteEndpoints implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    /** The most endpoints one request probes. */
    public const LIMIT = 100;

    public function __construct(public int $siteId) {}

    public function handle(EndpointProber $prober): void
    {
        $prober->identify($this->siteId, self::LIMIT);
    }
}
