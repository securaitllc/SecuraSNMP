<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard payload is cached (see DashboardController) so the many NOC
 * screens + the wallboard TV don't each recompute it every poll. Any successful
 * state-changing request (an operator acking/clearing/dispatching an alarm,
 * pausing a circuit, etc.) must invalidate that cache so the operator sees their
 * own action immediately instead of up-to-8s-stale data. Poller changes come
 * from artisan processes (not HTTP) and simply surface on the next cache window.
 */
class FlushDashboardCacheOnWrite
{
    /**
     * POSTs that change nothing: the live graphs re-probe a device every few seconds.
     * Flushing on them meant one open live graph kept the cache permanently empty, so
     * every dashboard and wallboard poll rebuilt the payload from scratch.
     */
    private const READ_ONLY_PROBES = [
        'api/devices/*/ping',
        'api/devices/*/health-live',
        'api/circuits/*/bandwidth-live',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && $response->getStatusCode() < 300
            && ! $request->is(self::READ_ONLY_PROBES)) {
            Cache::forget('dashboard.payload');
        }

        return $response;
    }
}
