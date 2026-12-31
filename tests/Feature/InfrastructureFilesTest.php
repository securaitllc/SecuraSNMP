<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/** Deployment files and migrations that no request ever exercises. */
class InfrastructureFilesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_interface_health_migration_rolls_back_and_reapplies(): void
    {
        $migration = require database_path('migrations/2026_07_31_000002_add_health_fields_to_device_interfaces.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('device_interfaces', 'health_ack_at'));
        $this->assertFalse(Schema::hasColumn('device_interfaces', 'flap_count'));

        // A second rollback finds nothing left to drop and must not fail either.
        $migration->down();

        $migration->up();
        $this->assertTrue(Schema::hasColumn('device_interfaces', 'health_ack_at'));
    }

    public function test_every_php_role_in_the_portainer_stack_gets_the_endpoint_watch_settings(): void
    {
        $services = Yaml::parseFile(base_path('docker-compose.portainer.yml'))['services'];
        $endpoint = fn (string $name) => array_filter(
            $services[$name]['environment'],
            fn (string $key) => str_starts_with($key, 'ENDPOINT_'),
            ARRAY_FILTER_USE_KEY,
        );

        $this->assertNotSame([], $endpoint('pollers'));
        foreach (['app', 'app2', 'worker'] as $name) {
            $this->assertSame($endpoint('pollers'), $endpoint($name), "{$name} must get the same endpoint watch settings as pollers");
        }
        // Probing stays off unless the stack turns it on.
        $this->assertSame('${ENDPOINT_PROBE_ENABLED:-false}', $endpoint('worker')['ENDPOINT_PROBE_ENABLED']);
        $this->assertSame('${ENDPOINT_SWEEP_ENABLED:-false}', $endpoint('worker')['ENDPOINT_SWEEP_ENABLED']);
    }

    public function test_the_portainer_stack_does_not_point_at_an_enum_service_it_does_not_run(): void
    {
        $services = Yaml::parseFile(base_path('docker-compose.portainer.yml'))['services'];

        $this->assertArrayNotHasKey('enum', $services);
        foreach (['app', 'app2', 'worker'] as $name) {
            $this->assertSame('${OSINT_ENUM_URL:-}', $services[$name]['environment']['OSINT_ENUM_URL']);
        }
    }

    public function test_local_secrets_and_runtime_state_are_kept_out_of_the_build_context(): void
    {
        $rules = array_map('trim', file(base_path('.dockerignore')));

        foreach ([
            '.env*', '!.env.example', '**/*.local', '/.remember', '/.playwright-mcp', '/graphify-out',
            '/storage/app/*', '/storage/framework/sessions/*', '/storage/framework/cache/*',
            '/storage/framework/views/*', '/tests', '/composer.phar', '/.phpunit.result.cache',
        ] as $rule) {
            $this->assertContains($rule, $rules);
        }
        // The exception must come after the rule it carves out of.
        $this->assertGreaterThan(array_search('.env*', $rules, true), array_search('!.env.example', $rules, true));

        // Nothing the Dockerfile copies by name may be ignored.
        foreach (['composer.json', 'composer.lock', 'package.json', 'bun.lock', 'docker/entrypoint.sh', 'docker/nginx.conf',
            'docker/php.ini', 'docker/php-fpm-pool.conf', 'docker/snmptrapd.conf', 'docker/trap-handler.sh'] as $needed) {
            $this->assertFileExists(base_path($needed));
            $this->assertNotContains('/'.$needed, $rules);
            $this->assertNotContains($needed, $rules);
        }
    }
}
