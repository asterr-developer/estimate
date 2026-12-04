<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProposalTaskFeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_task_feed_is_compact_isolated_and_keeps_moscow_dates_and_revision_rules(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(12, 0));
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $proposal = function (User $user, array $state = [], array $fields = []) {
            return DB::table('proposals')->insertGetId($state + [
                'owner' => 'user:'.$user->id, 'share_token' => bin2hex(random_bytes(32)), 'created_at' => now(),
                'snapshot' => json_encode($fields + [
                    'title' => 'Order', 'client' => 'Customer', 'total' => 10000,
                    'lines' => [['name' => 'Private detail']], 'sender_details' => 'Private requisites',
                ]),
            ]);
        };
        $changes = $proposal($owner, ['revision_requested_at' => now()], ['valid_until' => '2026-12-07']);
        $pending = $proposal($owner, [], ['valid_until' => '2026-12-08']);
        $proposal($other, ['revision_requested_at' => now()], ['valid_until' => '2026-12-05']);
        $old = $proposal($owner, ['accepted_at' => now()], ['payments' => [['label' => 'Stage', 'amount' => 10000, 'due_on' => '2026-12-02']]]);
        $revision = $proposal($owner, ['accepted_at' => now(), 'revision_of' => $old], [
            'change_type' => 'revision', 'payments' => [['label' => 'Stage', 'amount' => 10000, 'due_on' => '2026-12-03']],
        ]);
        DB::table('proposal_contact_tasks')->insert(['proposal_id' => $pending, 'state' => 'done']);
        $stale = DB::table('workspace_records')->insertGetId([
            'user_id' => $owner->id, 'kind' => 'drafts', 'updated_at' => '2026-11-27 20:59:59',
            'payload' => json_encode(['title' => 'Old', 'client' => 'Customer', 'lines' => [['name' => 'Private']]]),
        ]);
        DB::table('workspace_records')->insert([
            'user_id' => $owner->id, 'kind' => 'drafts', 'updated_at' => '2026-11-27 21:00:00',
            'payload' => json_encode(['title' => 'Not stale', 'lines' => []]),
        ]);

        $this->actingAs($owner)->getJson('/api/proposal-tasks')->assertOk()
            ->assertJsonCount(1, 'changes')->assertJsonPath('changes.0.id', $changes)
            ->assertJsonCount(1, 'expiring')->assertJsonPath('expiring.0.id', $changes)
            ->assertJsonCount(1, 'overdue')->assertJsonPath('overdue.0.id', $revision)
            ->assertJsonPath('overdue.0.payment.remaining', 10000)
            ->assertJsonCount(1, 'stale')->assertJsonPath('stale.0.id', $stale)
            ->assertJsonPath('contacts.0.contact_task.state', 'done')
            ->assertJsonMissingPath('changes.0.snapshot.lines')->assertJsonMissingPath('changes.0.snapshot.sender_details')
            ->assertJsonMissingPath('stale.0.data.lines');
        $this->getJson('/api/proposal-tasks?counts=1')->assertExactJson(['changes' => 1, 'expiring' => 1, 'stale' => 1, 'overdue' => 1]);
        $this->getJson('/api/workspace/drafts/'.$stale)->assertOk()->assertJsonPath('data.lines.0.name', 'Private');
        $this->actingAs($other)->getJson('/api/workspace/drafts/'.$stale)->assertNotFound();
    }
}
