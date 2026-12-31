<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Auth;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sanctum's EnsureFrontendRequestsAreStateful only boots the session/CSRF
        // pipeline for requests it recognizes as coming from the SPA frontend
        // (matched via Referer/Origin against config('sanctum.stateful')). Real
        // browser requests always send Origin; the test HTTP client does not,
        // so simulate it here for every test.
        $this->withHeader('Referer', (string) config('app.url'));

        // Webhook URLs must resolve to be accepted (a name with no answer is refused,
        // see WebhookUrl::vet). Tests must not depend on live DNS, so names that do
        // not resolve here answer with a public address; localhost etc. stay real.
        \App\Support\WebhookUrl::$resolver = function (string $host): array {
            $ips = gethostbynamel($host) ?: [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
                if (! empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }

            return $ips !== [] ? $ips : ['93.184.215.14'];
        };
    }

    protected function tearDown(): void
    {
        \App\Support\WebhookUrl::$resolver = null;
        // Code that budgets its own run time (an SSH session does) must not leave that
        // limit on the rest of the suite, which is one long process.
        @set_time_limit(0);
        parent::tearDown();
    }

    /**
     * @return \Illuminate\Testing\TestResponse
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);

        // Illuminate\Auth\Middleware\Authenticate::authenticate() calls
        // Auth::shouldUse() on the guard that authenticated the request, which
        // mutates the shared AuthManager singleton's default guard/cached guard
        // instances for the remainder of the test process. In production each
        // request is a fresh PHP process so this is harmless; in a single test
        // method issuing multiple simulated requests (e.g. actingAs() ->
        // postJson('/api/logout') -> assertGuest()) it leaks auth state between
        // "requests". Forget the resolved auth manager after each call so the
        // next assertion/request re-resolves guards fresh, exactly like a new
        // request would.
        $this->app->forgetInstance('auth');
        Auth::clearResolvedInstances();

        return $response;
    }
}
