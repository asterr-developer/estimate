<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProjectWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_counts_accepted_work_once_and_reminders_are_deduplicated(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(12, 0));
        $owner = User::factory()->create();
        config(['miniapp.owner_id' => $owner->id, 'miniapp.token' => 'fake-token', 'miniapp.reminder_chat_id' => '123']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        Http::preventStrayRequests();

        $create = function (string $token, int $total, ?int $parent = null, ?string $type = null) use ($owner) {
            return DB::table('proposals')->insertGetId([
                'owner' => 'user:'.$owner->id, 'share_token' => str_repeat($token, 64),
                'revision_of' => $parent, 'accepted_at' => now(), 'created_at' => now(),
                'snapshot' => json_encode(['title' => 'Проект', 'client' => 'Клиент', 'total' => $total,
                    'change_type' => $type, 'payments' => [['label' => 'Аванс', 'amount' => $total, 'due_on' => '2026-12-01']]]),
            ]);
        };
        $base = $create('a', 10000);
        $create('b', 12000, $base, 'revision');
        $create('c', 3000, $base, 'additional_work');
        $this->actingAs($owner)->getJson('/api/projects/'.str_repeat('a', 64))->assertOk()
            ->assertJsonPath('summary.agreed', 15000)->assertJsonPath('summary.remaining', 15000)
            ->assertJsonPath('summary.accepted_count', 2);
        $this->getJson('/api/proposal-list')->assertOk()
            ->assertJsonPath('items.0.next_action', 'check_payment')
            ->assertJsonPath('items.1.next_action', 'check_payment')
            ->assertJsonPath('items.2.next_action', null);
        $this->getJson('/api/proposals')->assertOk()
            ->assertJsonPath('0.payment_follow_up', true)
            ->assertJsonPath('1.payment_follow_up', true)
            ->assertJsonPath('2.payment_follow_up', false);

        $this->artisan('estimate:remind')->expectsOutput('Отправлено: 5')->assertSuccessful();
        $this->artisan('estimate:remind')->expectsOutput('Отправлено: 0')->assertSuccessful();
        Http::assertSentCount(5);
        $this->getJson('/api/telegram/status')->assertOk()->assertJsonPath('reminders_configured', true)
            ->assertJsonStructure(['last_reminder_at', 'last_reminder_status']);
        $this->actingAs(User::factory()->create())->getJson('/api/telegram/status')->assertOk()
            ->assertJsonPath('last_reminder_at', null)->assertJsonPath('reminders_configured', false);
        $this->assertDatabaseCount('proposal_reminder_deliveries', 5);
    }
    public function test_telegram_customer_gets_payment_reminders_and_owner_gets_weekly_overdue_notice(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(12, 0));
        $owner = User::factory()->create();
        config(['miniapp.token' => 'fake-token', 'miniapp.reminder_chats' => json_encode([$owner->id => '123'])]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        Http::preventStrayRequests();
        $id = DB::table('proposals')->insertGetId([
            'owner' => 'user:'.$owner->id, 'share_token' => str_repeat('d', 64),
            'accepted_at' => now(), 'created_at' => now(),
            'snapshot' => json_encode(['title' => 'Project', 'client' => 'Customer', 'total' => 10000,
                'payments' => [['label' => 'Deposit', 'amount' => 10000, 'due_on' => '2026-12-04']]]),
        ]);
        DB::table('mini_requests')->insert([
            'user_id' => $owner->id, 'visitor' => 'tg:456', 'customer' => 'Customer',
            'proposal_id' => $id, 'items' => '[]', 'subject' => 'Project',
        ]);

        foreach ([2, 0, 1, 2, 0] as $index => $expected) {
            $day = [1, 2, 4, 5, 6][$index];
            $this->travelTo(now()->setDate(2026, 12, $day)->setTime(12, 0));
            $this->assertSame($expected, app(\App\Support\ProposalReminders::class)->deliver());
        }
        $this->travelTo(now()->setDate(2026, 12, 12)->setTime(12, 0));
        $this->assertSame(2, app(\App\Support\ProposalReminders::class)->deliver());
        $this->assertSame(0, app(\App\Support\ProposalReminders::class)->deliver());
        Http::assertSent(fn ($request) => (string) $request['chat_id'] === '456');
        Http::assertSent(fn ($request) => (string) $request['chat_id'] === '123');
    }

    public function test_deposit_remains_linked_to_original_document_after_revision_and_extra_work(): void
    {
        $owner = User::factory()->create(['name' => 'test']);
        $this->seed(\Database\Seeders\PortfolioOrderSeeder::class);
        $this->seed(\Database\Seeders\PortfolioOrderSeeder::class);
        $this->assertDatabaseCount('proposals', 3);
        $versions = DB::table('proposals')->orderBy('id')->get();
        $this->actingAs($owner)->getJson('/api/projects/'.$versions[0]->share_token)->assertOk()
            ->assertJsonPath('summary.agreed', 8400000)->assertJsonPath('summary.paid', 3000000)
            ->assertJsonPath('summary.remaining', 5400000)->assertJsonPath('summary.components.0.paid', 3000000)
            ->assertJsonPath('summary.components.1.kind', 'additional_work')
            ->assertJsonPath('versions.0.receipts.0.proposal_id', $versions[0]->id);
        $this->getJson('/api/proposals/'.$versions[1]->share_token)->assertOk()
            ->assertJsonPath('comparison.total_delta', 1200000)
            ->assertJsonMissingPath('comparison.previous_snapshot');
        $this->actingAs(User::factory()->create())->getJson('/api/projects/'.$versions[0]->share_token)->assertNotFound();
    }
    public function test_order_balance_changes_through_public_acceptance_and_owner_payment_routes(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $input = ['title' => 'Каталог', 'sender' => 'Маяк', 'client' => 'Север', 'discount' => 0, 'advance_percent' => 50];
        $publish = fn (int $price, array $extra = []) => $this->postJson('/api/proposals', array_replace($input, $extra) + [
            'lines' => [['name' => 'Работы', 'price' => $price, 'quantity' => 1]],
        ])->assertCreated()->json();
        $accept = fn (array $proposal) => $this->postJson('/api/proposals/'.$proposal['token'].'/accept', ['name' => 'Анна'])->assertOk();
        $base = $publish(60000);
        $url = '/api/projects/'.$base['token'];
        $accept($base);
        $this->getJson($url)->assertJsonPath('summary.remaining', 6000000);
        $this->postJson('/api/proposals/'.$base['token'].'/receipts', [
            'payment_index' => 0, 'paid_on' => today('Europe/Moscow')->toDateString(),
            'amount' => 3000000, 'request_id' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertOk();
        $this->getJson($url)->assertJsonPath('summary.remaining', 3000000);
        $revision = $publish(72000, ['revision_of' => $base['id']]);
        $this->getJson($url)->assertJsonPath('summary.agreed', 6000000);
        $accept($revision);
        $this->getJson('/api/proposals/'.$revision['token'])->assertOk()
            ->assertJsonPath('payments.remaining', 4200000)->assertJsonPath('payments.requires_reconciliation', true)
            ->assertJsonCount(0, 'payments.schedule');
        $this->getJson($url)->assertJsonPath('summary.remaining', 4200000);
        $extra = $publish(12000, ['revision_of' => $revision['id'], 'change_type' => 'additional_work']);
        $accept($extra);
        $this->getJson($url)->assertJsonPath('summary.remaining', 5400000)
            ->assertJsonPath('summary.components.0.paid', 3000000)->assertJsonPath('summary.components.1.paid', 0);
    }
}
