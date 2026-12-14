<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An account still on a password someone else set can do one thing: replace it.
 * Hiding the app in the browser would not be enough, so the API refuses everything
 * else until the password is changed.
 */
class EnsurePasswordChanged
{
    /** Endpoints reachable before the change, so it can be completed (or abandoned). */
    private const ALLOW = [
        'api/password',
        'api/logout',
        'api/user',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->must_change_password || in_array($request->path(), self::ALLOW, true)) {
            return $next($request);
        }

        return response()->json([
            'message' => 'You must set a new password to continue.',
            'password_change_required' => true,
        ], 403);
    }
}
