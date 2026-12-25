<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceMetricHistory;
use App\Models\MailSetting;
use App\Models\MapSetting;
use App\Models\Site;
use App\Models\User;
use App\Services\EdgeConnectAlarmPoller;
use App\Services\FortiGateLogAlarms;
use App\Services\HostnamePoller;
use App\Services\MailConfigurator;
use App\Services\TunnelCorrelation;
use App\Support\ProcessError;
use App\Support\WebhookUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regressions for the confirmed findings of security audit run 1 (2026-12-01).
 */
class SecurityAuditRun1Test extends TestCase
{
    use RefreshDatabase;

    private function enrolledAdmin(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'admin',
            'password' => Hash::make('PeerPassw0rd99'),
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
        ], $attrs));
    }

    private function editBody(User $u, array $extra = []): array
    {
        return array_merge(['name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'is_active' => true], $extra);
    }

    // ── Peer-admin takeover by demoting first ────────────────────────────────

    public function test_an_admin_cannot_demote_a_peer_admin(): void
    {
        $a = User::factory()->create(['role' => 'admin']);
        $p = $this->enrolledAdmin(['mfa_required' => true]);

        $this->actingAs($a)->putJson("/api/users/{$p->id}", $this->editBody($p, ['role' => 'viewer']))->assertStatus(403);
        $this->assertSame('admin', $p->fresh()->role);
    }

    public function test_a_password_reset_cannot_hide_behind_a_requested_role(): void
    {
        $a = User::factory()->create(['role' => 'admin']);
        $v = User::factory()->create(['role' => 'viewer']);

        // Resetting a viewer's password is fine; doing it while promoting them to
        // admin in the same request is not (the peer bar uses the higher role).
        $this->actingAs($a)->putJson("/api/users/{$v->id}", $this->editBody($v, ['role' => 'admin', 'password' => 'Takeover12345X']))->assertStatus(403);
        $this->actingAs($a)->putJson("/api/users/{$v->id}", $this->editBody($v, ['password' => 'Takeover12345X']))->assertOk();
    }

    public function test_an_admin_can_still_promote_a_lower_account_to_admin(): void
    {
        $a = User::factory()->create(['role' => 'admin']);
        $an = User::factory()->create(['role' => 'analyst']);

        $this->actingAs($a)->putJson("/api/users/{$an->id}", $this->editBody($an, ['role' => 'admin']))->assertOk();
        $this->assertSame('admin', $an->fresh()->role);
    }

    // ── MFA wipe on an unrelated edit ────────────────────────────────────────

    public function test_an_edit_without_the_flag_never_removes_a_second_factor(): void
    {
        config(['mfa.enforced' => true]);
        $a = $this->enrolledAdmin();
        $p = $this->enrolledAdmin();

        $this->actingAs($a)->putJson("/api/users/{$p->id}", $this->editBody($p, ['name' => 'Renamed']))->assertOk();

        $this->assertTrue($p->fresh()->hasTwoFactorEnabled());
    }

    public function test_an_explicit_authorised_mfa_off_wipes_and_revokes(): void
    {
        $sa = User::factory()->create(['role' => 'super_admin']);
        $p = $this->enrolledAdmin(['mfa_required' => true]);
        $epoch = $p->session_epoch;

        $this->actingAs($sa)->putJson("/api/users/{$p->id}", $this->editBody($p, ['mfa_required' => false]))->assertOk();

        $p->refresh();
        $this->assertFalse($p->hasTwoFactorEnabled());
        $this->assertNotSame($epoch, $p->session_epoch);
    }

    // ── Secrets in the audit log and error text ──────────────────────────────

    public function test_webhook_urls_are_not_kept_in_the_audit_log(): void
    {
        $a = User::factory()->create(['role' => 'admin']);
        $url = 'https://hooks.slack.com/services/T0AUDIT0/B0AUDIT0/AuditRunOneCanary';

        $this->actingAs($a)->postJson('/api/notification-channels', [
            'name' => 'noc', 'type' => 'slack', 'min_severity' => 'critical', 'enabled' => true,
            'config' => ['webhook_url' => $url],
        ])->assertCreated();

        $this->assertStringNotContainsString('AuditRunOneCanary', json_encode(AuditLog::pluck('changes')));
    }

    public function test_the_map_key_test_never_returns_the_key(): void
    {
        $a = User::factory()->create(['role' => 'admin']);
        MapSetting::query()->updateOrCreate(['id' => 1], ['provider' => 'carto', 'api_key' => 'CANARYmapKEY9876']);
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host for https://basemaps.cartocdn.com/x.png?key=CANARYmapKEY9876'));

        $res = $this->actingAs($a)->postJson('/api/map-settings/test')->assertOk();

        $this->assertStringNotContainsString('CANARYmapKEY9876', $res->getContent());
    }

    public function test_process_command_lines_are_scrubbed(): void
    {
        $msg = "Health poll failed: The process \"'snmpwalk' '-v2c' '-c' 'fleet\"comm' '10.0.0.1'\" exceeded the timeout of 30 seconds.";

        $this->assertStringNotContainsString('fleet', ProcessError::safe($msg));
        $this->assertStringContainsString('[command redacted]', ProcessError::safe($msg));
        $this->assertContains(\App\Logging\ScrubProcessCommands::class, config('logging.channels.single.tap'));
    }

    // ── Outbound and mail ────────────────────────────────────────────────────

    public function test_a_webhook_host_with_no_dns_answer_is_refused(): void
    {
        WebhookUrl::$resolver = fn (string $h) => [];

        $this->assertFalse(WebhookUrl::isSafe('http://late.audit.example:18311/hook'));
    }

    public function test_starttls_is_mandatory_when_selected(): void
    {
        MailSetting::query()->updateOrCreate(['id' => 1], [
            'enabled' => true, 'host' => '127.0.0.1', 'port' => 587, 'encryption' => 'tls',
            'username' => 'noc', 'password' => 'dummy', 'from_address' => 'nodus@example.test',
        ]);

        MailConfigurator::apply();

        $this->assertTrue(config('mail.mailers.smtp.require_tls'));
    }

    // ── Device secrets bound to the address ──────────────────────────────────

    private function device(array $attrs = []): Device
    {
        return Device::factory()->create(array_merge([
            'ip_address' => '10.20.30.1', 'vendor' => 'juniper', 'role' => 'switch',
            'snmp_version' => 'v2c', 'snmp_community' => 'fleet-community',
        ], $attrs));
    }

    private function deviceBody(Device $d, array $extra = []): array
    {
        return array_merge([
            'site_id' => $d->site_id, 'name' => $d->name, 'ip_address' => $d->ip_address,
            'vendor' => $d->vendor, 'role' => $d->role, 'status' => 'active', 'snmp_version' => 'v2c',
        ], $extra);
    }

    public function test_moving_a_device_drops_its_stored_secrets(): void
    {
        $a = User::factory()->create(['role' => 'admin']);
        $d = $this->device();

        $this->actingAs($a)->putJson("/api/devices/{$d->id}", $this->deviceBody($d, ['ip_address' => '198.51.100.9']))->assertOk();
        $this->assertNull($d->fresh()->snmp_community);

        // Unmoved edits keep them.
        $e = $this->device(['ip_address' => '10.20.30.2']);
        $this->actingAs($a)->putJson("/api/devices/{$e->id}", $this->deviceBody($e, ['name' => 'renamed']))->assertOk();
        $this->assertSame('fleet-community', $e->fresh()->snmp_community);
    }

    public function test_the_ssh_pin_is_cleared_only_by_a_super_admin_and_never_with_a_move(): void
    {
        $a = User::factory()->create(['role' => 'admin']);
        $sa = User::factory()->create(['role' => 'super_admin']);
        $d = $this->device(['ssh_host_key' => 'ssh-ed25519 AAAAPINNED']);

        $this->actingAs($a)->putJson("/api/devices/{$d->id}", $this->deviceBody($d, ['clear_ssh_host_key' => true]))->assertStatus(403);
        $this->actingAs($sa)->putJson("/api/devices/{$d->id}", $this->deviceBody($d, ['ip_address' => '198.51.100.11', 'clear_ssh_host_key' => true]))->assertStatus(422);
        $this->assertSame('ssh-ed25519 AAAAPINNED', $d->fresh()->ssh_host_key);

        $this->actingAs($sa)->putJson("/api/devices/{$d->id}", $this->deviceBody($d, ['clear_ssh_host_key' => true]))->assertOk();
        $this->assertNull($d->fresh()->ssh_host_key);
    }

    // ── Device-reported and exporter-reported data ───────────────────────────

    public function test_a_reported_sysname_cannot_take_another_sites_tunnel_token(): void
    {
        $b = '.1.3.6.1.4.1.23867.3.1.1.2.1.1.';
        $walker = fn (string $name, string $source, int $type) => fn (Device $d, string $oid) => [
            '.1.3.6.1.2.1.1.3.0' => 'DISMAN-EVENT-MIB::sysUpTimeInstance = Timeticks: (1) 0:00:00.01',
            $b.'4' => $b.'4.7 = STRING: "'.$name.'"', $b.'5' => $b.'5.7 = STRING: "x"',
            $b.'6' => $b.'6.7 = STRING: "'.$source.'"', $b.'9' => $b.'9.7 = INTEGER: 1', $b.'13' => $b.'13.7 = INTEGER: '.$type,
        ][$oid] ?? '';
        $mk = fn (string $site, string $name) => Device::factory()->create([
            'site_id' => Site::factory()->create(['name' => $site])->id, 'role' => 'edgeconnect', 'vendor' => 'silverpeak', 'name' => $name,
        ]);
        $hub = $mk('HQ-site', 'XX0001-HUB01');
        $rogue = $mk('Rogue-site', 'TX0042-SC900_SDW');
        $spoke = $mk('Spoke-site', 'TX0050-SC777_SDW');

        (new EdgeConnectAlarmPoller($walker('tunnel_down', 'to_XX0001-HUB01_INET1-INET1', 65537)))->poll($spoke);
        (new EdgeConnectAlarmPoller($walker('nexthop_unreachable', 'gw:198.51.100.9', 196625)))->poll($rogue);
        DeviceMetricHistory::create(['device_id' => $rogue->id, 'recorded_at' => now(), 'response_time_ms' => 2.0]);
        (new HostnamePoller(fn () => 'SNMPv2-MIB::sysName.0 = STRING: XX0001-HUB01'))->poll($rogue->fresh());

        $spokeAlarm = DeviceAlarm::where('device_id', $spoke->id)->firstOrFail();
        $this->assertNotContains($spokeAlarm->id, (new TunnelCorrelation)->analyze()['suppressed_alarm_ids']);
        $this->assertNotNull($hub);
    }

    public function test_text_inside_a_fortigate_field_cannot_replace_logdesc(): void
    {
        $raw = 'logdesc="SSL VPN login fail" user="x"logdesc="licenseexpired" msg="SSL user failed to logged in"';
        $esc = 'logdesc="SSL VPN login fail" user="x\"logdesc=\"ratingerror" status=failure';

        $spaced = 'logdesc="SSL VPN login fail" user="x" msg="license expired" reason="sslvpn_login_unknown_user" msg="SSL user failed to logged in"';

        // A dangling quote or a repeated key makes the line unparseable: no fields, no alarm.
        $this->assertSame([], FortiGateLogAlarms::parseFields($raw));
        $this->assertSame([], FortiGateLogAlarms::parseFields($spaced));
        $this->assertSame('SSL VPN login fail', FortiGateLogAlarms::parseFields($esc)['logdesc']);
        // No genuine msg after the user field: an injected msg is still never trusted.
        $noMsg = 'logdesc="Admin login failed" user="x" msg="license expired" status="failed"';
        $this->assertArrayNotHasKey('msg', FortiGateLogAlarms::parseFields($noMsg));
        $this->assertSame('Admin login failed', FortiGateLogAlarms::parseFields($noMsg)['logdesc']);

        // An unknown quoted field (not on the denylist) in front of msg also makes msg untrusted.
        $unknown = 'logdesc="Something" custom_note="x" msg="license expired" status="failed"';
        $this->assertArrayNotHasKey('msg', FortiGateLogAlarms::parseFields($unknown));
        $this->assertSame('FortiGuard rating error', FortiGateLogAlarms::parseFields(
            'date=2026-12-01 time=10:00:00 logid="0100022904" logdesc="FortiGuard rating error" msg="Rating error occurred"'
        )['logdesc']);
    }

    public function test_exceptions_in_log_context_are_scrubbed(): void
    {
        $e = new \RuntimeException("The process \"'snmpwalk' '-c' 'fleet-community' '10.0.0.1'\" exceeded the timeout of 30 seconds.");
        $logger = \Illuminate\Support\Facades\Log::channel('single');
        $handler = new \Monolog\Handler\TestHandler;
        $logger->getLogger()->pushHandler($handler);

        $logger->error('poll failed', ['exception' => $e]);

        $this->assertStringNotContainsString('fleet-community', json_encode($handler->getRecords()[0]->context));
    }

    public function test_out_of_range_exporter_values_are_bounded(): void
    {
        $ingestor = app(\App\Services\Flow\FlowIngestor::class);
        $ok = ['src_addr' => '10.0.0.1', 'dst_addr' => '8.8.8.8', 'bytes' => 100, 'packets' => 1, 'proto' => 'TCP', 'time_flow_start_ns' => 1_764_600_000_000_000_000];
        $poison = array_merge($ok, ['bytes' => 2 ** 62, 'sampling_rate' => 8, 'time_flow_start_ns' => 4_294_967_295_000_000_000]);

        $ingestor->ingest(array_map('json_encode', [$ok, $ok, $poison]));

        $rows = \App\Models\FlowRecord::all();
        $this->assertCount(3, $rows);
        $this->assertTrue($rows->every(fn ($r) => $r->bytes >= 0 && $r->bytes <= 9.0e18));
        $this->assertNull($rows->last()->flow_start);
    }
}
