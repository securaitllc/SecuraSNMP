<?php

namespace Tests\Feature;

use App\Models\OsintCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Adding indicators to a case that already exists.
 *
 * Creating a case swept up whatever the workspace had collected; afterwards the only
 * way in was typing indicators one at a time, so a second round of searching produced
 * a SECOND case instead of enriching the first.
 */
class OsintCaseEnrichTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    private function aCase(User $owner): OsintCase
    {
        return OsintCase::create([
            'case_number' => OsintCase::nextCaseNumber(),
            'title' => 'Phishing investigation', 'severity' => 'high',
            'status' => 'investigating', 'owner_id' => $owner->id, 'mitre' => [],
        ]);
    }

    public function test_a_batch_of_harvested_indicators_attaches_to_an_existing_case(): void
    {
        $user = $this->superAdmin();
        $case = $this->aCase($user);

        $this->actingAs($user)->postJson("/api/osint/cases/{$case->id}/iocs", [
            'iocs' => [
                ['type' => 'domain', 'value' => 'evil.example', 'confidence' => 'high', 'source' => 'whois'],
                ['type' => 'ip', 'value' => '45.133.1.77', 'source' => 'dns'],
            ],
        ])->assertCreated()->assertJsonPath('added', 2);

        $this->assertSame(2, $case->fresh()->iocs()->count());
    }

    public function test_re_running_the_same_lookup_adds_only_what_is_new(): void
    {
        // Investigators pivot and re-search constantly; a second pass must not fill the
        // case with duplicates, and must say plainly how many were already there.
        $user = $this->superAdmin();
        $case = $this->aCase($user);
        $batch = ['iocs' => [
            ['type' => 'domain', 'value' => 'evil.example'],
            ['type' => 'ip', 'value' => '45.133.1.77'],
        ]];

        $this->actingAs($user)->postJson("/api/osint/cases/{$case->id}/iocs", $batch)->assertCreated();

        $batch['iocs'][] = ['type' => 'email', 'value' => 'a@evil.example'];

        $this->actingAs($user)->postJson("/api/osint/cases/{$case->id}/iocs", $batch)
            ->assertCreated()
            ->assertJsonPath('added', 1)
            ->assertJsonPath('duplicates', 2);

        $this->assertSame(3, $case->fresh()->iocs()->count());
    }

    public function test_adding_one_indicator_by_hand_still_works(): void
    {
        $user = $this->superAdmin();
        $case = $this->aCase($user);

        $this->actingAs($user)->postJson("/api/osint/cases/{$case->id}/iocs", [
            'type' => 'hash', 'value' => 'd41d8cd98f00b204e9800998ecf8427e',
        ])->assertCreated();

        $this->assertSame(1, $case->fresh()->iocs()->count());
    }

    public function test_a_malformed_batch_is_rejected_whole(): void
    {
        // A bad row must not leave the case half-populated.
        $user = $this->superAdmin();
        $case = $this->aCase($user);

        $this->actingAs($user)->postJson("/api/osint/cases/{$case->id}/iocs", [
            'iocs' => [
                ['type' => 'domain', 'value' => 'good.example'],
                ['type' => 'not-a-type', 'value' => 'bad'],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, $case->fresh()->iocs()->count());
    }

    public function test_osint_stays_restricted_to_super_admins(): void
    {
        $owner = $this->superAdmin();
        $case = $this->aCase($owner);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson("/api/osint/cases/{$case->id}/iocs", [
            'iocs' => [['type' => 'domain', 'value' => 'evil.example']],
        ])->assertForbidden();
    }

    public function test_a_case_keeps_the_explanation_not_just_the_indicators(): void
    {
        // A case that lists "domain · inboxrupt.com" and nothing else leaves the next
        // reader to redo the investigation to learn why it is there.
        $user = $this->superAdmin();

        $id = $this->actingAs($user)->postJson('/api/osint/cases', [
            'title' => 'Suspicious applicant', 'severity' => 'high',
            'summary' => "a@mailonly.test — Suspicious, risk 60/100\n- Mail-only domain",
            'iocs' => [['type' => 'domain', 'value' => 'mailonly.test', 'note' => 'Suspicious 60/100. Mail-only domain.']],
        ])->assertCreated()->json('id');

        $this->actingAs($user)->postJson("/api/osint/cases/{$id}/iocs", [
            'iocs' => [['type' => 'ip', 'value' => '41.58.10.20', 'note' => 'IP the message was sent from.']],
            'finding' => 'Email from ceo@example.com — Malicious, risk 100/100',
        ])->assertCreated();

        $case = $this->actingAs($user)->getJson("/api/osint/cases/{$id}")->assertOk();
        $this->assertStringContainsString('Mail-only domain', $case->json('summary'));
        $this->assertStringContainsString('Malicious, risk 100/100', $case->json('summary'));
        $notes = collect($case->json('iocs'))->pluck('context.note', 'value');
        $this->assertSame('Suspicious 60/100. Mail-only domain.', $notes['mailonly.test']);
        $this->assertSame('IP the message was sent from.', $notes['41.58.10.20']);
    }

    public function test_the_same_finding_is_not_written_to_a_case_twice(): void
    {
        $user = $this->superAdmin();
        $case = $this->aCase($user);
        $body = ['iocs' => [['type' => 'domain', 'value' => 'evil.example']], 'finding' => 'evil.example — Malicious, risk 80/100'];

        $this->actingAs($user)->postJson("/api/osint/cases/{$case->id}/iocs", $body)->assertCreated();
        $this->actingAs($user)->postJson("/api/osint/cases/{$case->id}/iocs", $body)->assertCreated();

        $this->assertSame(1, substr_count((string) $case->fresh()->summary, 'Malicious, risk 80/100'));
    }

    public function test_findings_can_be_edited_by_the_analyst(): void
    {
        $user = $this->superAdmin();
        $case = $this->aCase($user);

        $this->actingAs($user)->postJson("/api/osint/cases/{$case->id}/status", [
            'status' => 'investigating', 'summary' => 'Confirmed with HR: applicant used an auto-apply service.',
        ])->assertOk();

        $this->assertSame('Confirmed with HR: applicant used an auto-apply service.', $case->fresh()->summary);
        $this->assertSame('investigating', $case->fresh()->status);
    }

    public function test_a_case_holds_the_full_result_of_the_lookups_that_built_it(): void
    {
        // The case shows each lookup as it looked when it ran, so the stored result
        // has to travel with it — including the pasted headers, which are the evidence.
        $user = $this->superAdmin();
        $lookup = \App\Models\OsintLookup::create([
            'actor_id' => $user->id, 'kind' => 'headers', 'target' => 'ceo@example.com', 'verdict' => 'malicious',
            'result' => ['risk' => ['verdict' => 'malicious', 'score' => 90], 'raw' => 'From: ceo@example.com'],
        ]);

        $id = $this->actingAs($user)->postJson('/api/osint/cases', [
            'title' => 'Spoofed CEO', 'severity' => 'high',
            'iocs' => [['type' => 'email', 'value' => 'ceo@example.com']],
            'lookup_ids' => [$lookup->id],
        ])->assertCreated()->json('id');

        $case = $this->actingAs($user)->getJson("/api/osint/cases/{$id}")->assertOk();
        $case->assertJsonPath('lookups.0.kind', 'headers');
        $case->assertJsonPath('lookups.0.result.risk.score', 90);
        $case->assertJsonPath('lookups.0.result.raw', 'From: ceo@example.com');
    }

    public function test_a_case_cannot_take_another_analysts_lookup_or_one_already_filed(): void
    {
        $user = $this->superAdmin();
        $other = $this->superAdmin();
        $filed = $this->aCase($other);
        $theirs = \App\Models\OsintLookup::create(['actor_id' => $other->id, 'kind' => 'ip', 'target' => '8.8.8.8']);
        $taken = \App\Models\OsintLookup::create(['actor_id' => $user->id, 'kind' => 'ip', 'target' => '1.1.1.1', 'case_id' => $filed->id]);
        $case = $this->aCase($user);

        $this->actingAs($user)->postJson("/api/osint/cases/{$case->id}/iocs", [
            'iocs' => [['type' => 'ip', 'value' => '8.8.8.8']],
            'lookup_ids' => [$theirs->id, $taken->id],
        ])->assertCreated();

        $this->assertNull($theirs->fresh()->case_id);
        $this->assertSame($filed->id, $taken->fresh()->case_id);
    }
}
