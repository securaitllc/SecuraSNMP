<?php

namespace App\Http\Middleware;

use App\Support\Access;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a route whose option the account's role does not have (App\Support\Access).
 * This is what takes an option away from a role that has it by default. Giving an
 * option to a lower role is honoured in EnsureUserHasRole.
 */
class EnforceRoleAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $feature = Access::featureFor($request->method(), (string) $request->route()?->uri());

        if ($feature !== null && $request->user() && ! Access::allows($request->user(), $feature)) {
            abort(403, 'Your role does not have access to this.');
        }

        return $next($request);
    }
}
