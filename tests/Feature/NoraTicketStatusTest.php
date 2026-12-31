<?php

namespace Tests\Feature;

use App\Models\Circuit;
use App\Models\Device;
use App\Models\DeviceAlarm;
use App\Models\DeviceNextHop;
use App\Models\IspTask;
use App\Models\NoraReply;
use App\Models\NoraRequest;
use App\Models\Site;
use App\Models\User;
use App\Services\AlarmGroupingService;
use App\Services\Lumen\NoraStatusParser;
use App\Services\Lumen\NoraTicketStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lumen's answer to a status request, read off the reply and shown next to the ticket.
 * The fixture is the first real NORA status reply (2026-12-14), verbatim.
 */
class NoraTicketStatusTest extends TestCase
{
    use RefreshDatabase;

    private const REAL = <<<'TXT'
Hello Massey Services NOC,

Thank you for reaching out. Here is the current status of ticket 35903659 for circuit 445452008 (Site #011 Leesburg, FL).

Current Status: Field — Open (Out-of-Service, Urgent)

Escalation Level: Level 1

Assigned Team: NA - Ethernet Access

Latest Activity

As of today (December 14, 2026 at approximately 10:24 AM CT), a Lumen technician has been assigned to the repair incident. The team is currently pending an ETA from the assigned field technician and will follow up with field services within 1 hour to secure that ETA.

Earlier today, a Level 1 escalation was processed following confirmation that the site is down, and the ticket was assigned to Anthony B. (Operations Technician II, Enterprise Repair – IP Ethernet), who is actively working the case.

Next Action

A LEC referral on the NNI is needed as the next step in the investigation. The Lumen team is coordinating accordingly.

If you have any questions or need to provide additional information, you can reach the repair team at 1-877-453-8353 (Option 1, 1, then enter ticket number 35903659), or reply to this email.
TXT;

    public function test_the_real_nora_status_reply_is_read_field_by_field(): void
    {
        $s = NoraStatusParser::parse(self::REAL);

        $this->assertSame('Field — Open (Out-of-Service, Urgent)', $s['status']);
        $this->assertSame('field', $s['stage']);
        $this->assertSame('Level 1', $s['escalation']);
        $this->assertSame('NA - Ethernet Access', $s['team']);
        $this->assertStringStartsWith('As of today (December 14, 2026', $s['activity']);
        $this->assertStringContainsString('assigned to Anthony B.', $s['activity']);
        $this->assertStringNotContainsString('LEC referral', $s['activity']);
        $this->assertSame('A LEC referral on the NNI is needed as the next step in the investigation. The Lumen team is coordinating accordingly.', $s['next_action']);
    }

    public function test_mail_without_a_status_line_is_not_a_status_reply(): void
    {
        $this->assertNull(NoraStatusParser::parse('Ticket 35903659 has been opened. A technician will call.'));
    }

    public function test_a_status_quoted_from_an_older_mail_is_not_read_as_the_new_one(): void
    {
        $body = "Thanks, we are checking.\n\n-----Original Message-----\nFrom: nora@lumen.com\nCurrent Status: Resolved";

        $this->assertNull(NoraStatusParser::parse($body));
    }

    public function test_resolved_and_closed_read_as_resolved(): void
    {
        $this->assertSame('resolved', NoraStatusParser::parse('Current Status: Closed — Service Restored')['stage']);
        $this->assertSame('open', NoraStatusParser::parse('Current Status: Open — Testing')['stage']);
    }

    public function test_only_verified_lumen_mail_sets_the_status_and_the_newest_wins(): void
    {
        $this->reply(self::REAL, now()->subHour(), true);
        $this->reply("Current Status: Closed — Resolved\nticket 35903659", now()->subMinutes(5), false);   // forged

        $map = NoraTicketStatus::forTickets(['#35903659']);
        $this->assertSame('Field — Open (Out-of-Service, Urgent)', NoraTicketStatus::lookup($map, 'LUMEN-35903659')['status']);

        $this->reply("Current Status: Closed — Service Restored\nticket 35903659", now(), true);
        $map = NoraTicketStatus::forTickets(['35903659']);
        $this->assertSame('resolved', NoraTicketStatus::lookup($map, '35903659')['stage']);
    }

    public function test_the_dashboard_isp_group_and_the_circuits_list_carry_lumens_status(): void
    {
        $site = Site::factory()->create(['name' => '#011 Leesburg FL']);
        $dev = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        $c = Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'Lumen', 'circuit_id' => '445452008', 'wan_interface' => 'wan1', 'gateway_ip' => '63.212.186.49', 'status' => 'up', 'isp_ticket' => '35903659']);
        DeviceNextHop::create(['device_id' => $dev->id, 'ip_address' => '63.212.186.49', 'interface' => 'wan1']);
        DeviceAlarm::factory()->create(['device_id' => $dev->id, 'alarm_id' => 'ec:196625:gw:63.212.186.49', 'severity' => 'critical', 'description' => 'Next-hop unreachable — gw:63.212.186.49']);
        $this->reply(self::REAL, now(), true);

        $group = collect((new AlarmGroupingService)->grouped($site->id)[0]['groups'])->firstWhere('kind', 'circuit');
        $this->assertSame('Level 1', $group['ticket']['lumen_status']['escalation']);

        $this->actingAs(User::factory()->create(['role' => 'viewer']))
            ->getJson('/api/circuits')->assertOk()
            ->assertJsonPath('0.lumen_status.status', 'Field — Open (Out-of-Service, Urgent)')
            ->assertJsonPath('0.lumen_status.team', 'NA - Ethernet Access');
        $this->assertSame($c->id, Circuit::first()->id);
    }

    /** Where a ticket stands is for everyone. The carrier's own words are for Help Desk and up, like the mail. */
    public function test_the_text_of_the_carriers_mail_is_kept_from_roles_below_help_desk(): void
    {
        $site = Site::factory()->create();
        $dev = Device::factory()->create(['site_id' => $site->id, 'role' => 'edgeconnect']);
        $c = Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'Lumen', 'circuit_id' => '445452008', 'wan_interface' => 'wan1', 'gateway_ip' => '63.212.186.49', 'status' => 'up', 'isp_ticket' => '35903659']);
        DeviceNextHop::create(['device_id' => $dev->id, 'ip_address' => '63.212.186.49', 'interface' => 'wan1']);
        DeviceAlarm::factory()->create(['device_id' => $dev->id, 'alarm_id' => 'ec:196625:gw:63.212.186.49', 'severity' => 'critical', 'description' => 'Next-hop unreachable — gw:63.212.186.49']);
        IspTask::create(['circuit_id' => $c->id, 'kind' => 'info', 'title' => 'Confirm power with Anthony B.', 'status' => 'open']);
        $this->reply(self::REAL, now(), true);

        foreach (['display' => ['/api/alarms/grouped'], 'viewer' => ['/api/alarms/grouped', '/api/circuits', '/api/watchlist']] as $role => $urls) {
            foreach ($urls as $url) {
                $body = $this->actingAs(User::factory()->create(['role' => $role]))->getJson($url)->assertOk()->getContent();
                $this->assertStringContainsString('Level 1', $body, "$role $url keeps the status");
                $this->assertStringNotContainsString('Anthony B.', $body, "$role $url");
                $this->assertStringNotContainsString('LEC referral', $body, "$role $url");
            }
        }
        $body = $this->actingAs(User::factory()->create(['role' => 'helpdesk']))->getJson('/api/alarms/grouped')->assertOk()->getContent();
        $this->assertStringContainsString('Anthony B.', $body);
        $this->assertStringContainsString('LEC referral', $body);
    }

    public function test_the_mailbox_shows_the_parsed_status_on_the_reply(): void
    {
        $this->reply(self::REAL, now(), true);

        $this->actingAs(User::factory()->create(['role' => 'super_admin']))
            ->getJson('/api/nora/mailbox')->assertOk()
            ->assertJsonPath('requests.0.replies.0.lumen_status.next_action', 'A LEC referral on the NNI is needed as the next step in the investigation. The Lumen team is coordinating accordingly.');
    }

    private function reply(string $body, $at, bool $verified): NoraReply
    {
        $site = Site::first() ?? Site::factory()->create();
        $circuit = Circuit::first() ?? Circuit::factory()->create(['site_id' => $site->id, 'isp_name' => 'Lumen', 'circuit_id' => '445452008']);
        $req = NoraRequest::create(['circuit_id' => $circuit->id, 'kind' => 'status', 'message_id' => '<'.uniqid().'@t>', 'subject' => 'Ticket status — 445452008', 'body' => 'status please', 'sent_by' => 'NOC', 'sent_at' => now()->subDay()]);

        return NoraReply::create([
            'nora_request_id' => $req->id, 'internet_message_id' => '<'.uniqid('r', true).'@lumen.com>',
            'from_address' => 'nora@lumen.com', 'authenticated' => $verified, 'subject' => 'RE: Ticket status',
            'received_at' => $at, 'ticket_number' => '35903659', 'body' => $body,
        ]);
    }
}
