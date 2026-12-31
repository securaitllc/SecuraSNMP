<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records every state-changing API request (POST/PUT/PATCH/DELETE) by an
 * authenticated user, plus the GETs that hand out files or bulk datasets — who
 * did what, to which object, with which (redacted) fields, and when.
 *
 * This is an audit trail, NOT a tamper-evident log: rows sit in an ordinary table
 * that anyone with database access can edit or delete undetected. Ship rows
 * off-host if that matters.
 *
 * Auth endpoints are skipped so credentials never reach the log; sign-in outcomes
 * are written by App\Listeners\RecordAuthEvent instead.
 */
class LogAudit
{
    private const SKIP = ['api/login', 'api/logout'];

    // Reads worth a row: exports/downloads and whole-table pulls (LOG-02). Every
    // other GET is a page load or a 30s poll and would drown the trail.
    private const AUDITED_READS = ['api/*/export', 'api/users', 'api/audit-logs', 'api/mac-addresses', 'api/endpoint-watch'];

    // Any input key that could carry a credential is stored as a marker, never a value.
    // Webhook/Slack/Teams URLs are credentials too: whoever holds one can post into the
    // channel. They are encrypted at rest and masked in the API, so not kept here either.
    private const SECRET_KEY = '/pass|secret|token|community|key|credential|auth|priv|otp|^code$|endpoint|url|webhook|session|pwd|jwt|cookie/i';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $path = ltrim($request->path(), '/');

        // The login throttle tripping is the brute-force signal — hand it to the
        // auth listener so it lands beside the other sign-in outcomes.
        if ($path === 'api/login' && $response->getStatusCode() === 429) {
            event(new Lockout($request));
        }

        $write = in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        if (! $write && ! ($request->isMethod('GET') && Str::is(self::AUDITED_READS, $path))) {
            return $response;
        }

        if (in_array($path, self::SKIP, true)) {
            return $response;
        }

        $user = $request->user();
        if ($user) {
            $target = collect($request->route()?->parameters() ?? [])->first(fn ($p) => $p instanceof Model);

            $row = [
                'action' => $write ? 'api.write' : 'api.read',
                'user_id' => $user->id,
                'user_name' => $user->name,
                'method' => $request->method(),
                'path' => mb_substr($path, 0, 255),
                'status' => $response->getStatusCode(),
                'target_type' => $target?->getMorphClass(),
                'target_id' => $target?->getKey(),
                'changes' => in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)
                    ? $this->redact($request->input()) ?: null
                    : null,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512) ?: null,
                'created_at' => now(),
            ];

            // The audit row must never be the thing that fails. If a value cannot be
            // stored, keep who did what and where, and say the detail was lost.
            try {
                AuditLog::create($row);
            } catch (\Throwable $e) {
                report($e);
                try {
                    AuditLog::create(['changes' => ['_unrecordable' => true]] + $row);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return $response;
    }

    /** Field names and non-secret values; long strings (avatars, configs) are clipped. */
    private function redact(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            // Invalid UTF-8 would make the JSON column throw and lose the audit row.
            $key = is_string($key) ? mb_scrub($key, 'UTF-8') : $key;
            if (is_string($key) && preg_match(self::SECRET_KEY, $key)) {
                $out[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $out[$key] = $this->redact($value);
            } elseif (is_float($value) && ! is_finite($value)) {
                // 1e999 in a JSON body decodes to INF, which cannot be encoded again.
                $out[$key] = '[not a number]';
            } else {
                $out[$key] = is_string($value) ? Str::limit(mb_scrub($value, 'UTF-8'), 200) : $value;
            }
        }

        return $out;
    }
}
