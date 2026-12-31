<?php

namespace Tests\Feature;

use App\Mail\NoraRequestMail;
use App\Models\Circuit;
use App\Models\IspTask;
use App\Models\NoraReply;
use App\Models\NoraRequest;
use App\Models\Site;
use App\Models\TroubleshootingNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class IspTaskReplyTest extends TestCase
{
    use RefreshDatabase;

    private function task(string $to = 'SMC@Lumen.com', bool $verified = true): IspTask
    {
        config(['nora.enabled' => true]);
        $c = Circuit::factory()->for(Site::factory())->create(['isp_name' => 'Lumen', 'circuit_id' => '445450001']);
        $reply = NoraReply::create([
            'internet_message_id' => '<'.uniqid('u', true).'@lumen.example>', 'from_address' => 'ticketing_noreply@lumen.com', 'authenticated' => $verified,
            'subject' => 'Lumen Ticket #: 30000001, Ticket Updated', 'received_at' => now(), 'circuit_id' => $c->id,
            'body' => "[Lumen]\r\n\r\nClick here<mailto:{$to}?subject=RE%3A%20Lumen%20Ticket%20%23:%2030000001,&body=By%20replying%20you%20agree.%0D%0ACustomer%20Reply%3A> and hit Send to reply to this email.\r\n\r\nPlease advised if you are set to 100mb/full duplex on your end?",
        ]);

        return IspTask::create(['circuit_id' => $c->id, 'nora_reply_id' => $reply->id, 'kind' => 'review', 'title' => 'Lumen asked for something', 'detail' => 'Please advised if you are set to 100mb/full duplex on your end?', 'status' => 'open', 'ticket_number' => '30000001']);
    }

    public function test_an_analyst_replies_to_a_lumen_ticket_update(): void
    {
        Mail::fake();
        $task = $this->task();
        $user = User::factory()->create(['role' => 'analyst', 'name' => 'Sam Analyst']);

        $row = collect($this->actingAs($user)->getJson('/api/isp-tasks')->assertOk()->json('data'))->firstWhere('id', $task->id);
        $this->assertSame(['to' => 'smc@lumen.com', 'subject' => 'RE: Lumen Ticket #: 30000001,'], $row['reply_to']);

        $this->actingAs($user)->postJson("/api/isp-tasks/{$task->id}/reply", ['body' => 'Yes, our port is fixed at 100 Mb full duplex.'])->assertOk();

        Mail::assertSent(NoraRequestMail::class, fn ($m) => $m->hasTo('smc@lumen.com'));
        $sent = NoraRequest::where('kind', 'portal_reply')->firstOrFail();
        $this->assertSame('RE: Lumen Ticket #: 30000001,', $sent->subject);
        $this->assertStringContainsString("Customer Reply:\nYes, our port is fixed at 100 Mb full duplex.\n\nSam Analyst", str_replace("\r", '', $sent->body));
        $this->assertSame('done', $task->fresh()->status);
        $this->assertTrue(TroubleshootingNote::where('circuit_id', $task->circuit_id)->where('carrier_content', true)->where('body', 'like', '%Replied to Lumen (smc@lumen.com)%')->exists());

        // Answered once: a second send is refused.
        $this->actingAs($user)->postJson("/api/isp-tasks/{$task->id}/reply", ['body' => 'again'])->assertStatus(422);
    }

    public function test_a_link_to_another_address_or_from_an_unverified_email_is_not_used(): void
    {
        Mail::fake();
        $user = User::factory()->create(['role' => 'analyst']);
        foreach ([$this->task('smc@lumen.com.evil.example'), $this->task('SMC@Lumen.com', false)] as $task) {
            $row = collect($this->actingAs($user)->getJson('/api/isp-tasks')->json('data'))->firstWhere('id', $task->id);
            $this->assertNull($row['reply_to']);
            $this->actingAs($user)->postJson("/api/isp-tasks/{$task->id}/reply", ['body' => 'x'])->assertStatus(422);
        }
        Mail::assertNothingSent();
    }

    public function test_help_desk_cannot_send_the_reply(): void
    {
        Mail::fake();
        $task = $this->task();
        $this->actingAs(User::factory()->create(['role' => 'helpdesk']))->postJson("/api/isp-tasks/{$task->id}/reply", ['body' => 'x'])->assertForbidden();
        Mail::assertNothingSent();
    }
}
