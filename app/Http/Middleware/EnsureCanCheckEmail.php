<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Admits users granted the email check, and super-admins, who have all of OSINT. */
class EnsureCanCheckEmail
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->canCheckEmail(), 403, 'You do not have access to the email check.');

        return $next($request);
    }
}
