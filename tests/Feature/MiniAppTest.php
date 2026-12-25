<?php

namespace Tests\Feature;

use App\Jobs\NotifyMiniClient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class MiniAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_telegram_request_creates_owner_draft_and_private_thread(): void
    {
        Bus::fake();
        $owner = User::factory()->create();
        config(['miniapp.token' => 'test-bot-token', 'miniapp.owner_id' => $owner->id, 'app.url' => 'https://estimate.example.test']);
        $headers = ['X-Telegram-Init-Data' => $this->initData(12345)];
        $this->getJson('/api/mini', ['X-Telegram-Init-Data' => $headers['X-Telegram-Init-Data'].'x'])->assertUnauthorized();
        $this->getJson('/api/mini', $headers)->assertOk()->assertJsonPath('catalog.0.id', 'audit');
        $id = $this->postJson('/api/mini/requests', [
            'items' => [['id' => 'audit', 'quantity' => 2]], 'comment' => 'Нужно к пятнице',
        ], $headers)->assertCreated()->json('id');
        $this->getJson('/api/mini', ['X-Telegram-Init-Data' => $this->initData(67890)])
            ->assertOk()->assertJsonCount(0, 'requests');
        $this->postJson("/api/mini/requests/$id/messages", ['comment' => 'Чужой вопрос'],
            ['X-Telegram-Init-Data' => $this->initData(67890)])->assertNotFound();

        $this->actingAs(User::factory()->create())->getJson('/api/telegram/inbox')->assertExactJson([]);
        $this->postJson("/api/telegram/inbox/$id/reply", ['comment' => 'Чужой ответ'])->assertNotFound();
        $this->actingAs($owner)->getJson('/api/workspace/drafts')->assertJsonPath('0.data.lines.0.quantity', 2);
        $this->getJson('/api/telegram/inbox')->assertJsonPath('0.messages.0.body', 'Нужно к пятнице');
        $proposal = $this->postJson('/api/proposals', [
            'title' => 'Сайт', 'sender' => 'Студия', 'client' => 'Анна', 'discount' => 0,
            'lines' => [['name' => 'Подготовка', 'price' => 18000, 'quantity' => 2]],
        ])->assertCreated()->json();
        $this->postJson("/api/telegram/inbox/$id/reply", ['comment' => 'Готово', 'proposal_id' => $proposal['id']])->assertOk();
        Bus::assertDispatched(NotifyMiniClient::class);
        $this->getJson('/api/mini?catalog_only=1', $headers)->assertOk()
            ->assertJsonPath('requests', [])->assertJsonPath('catalog.0.id', 'audit');
        $this->getJson('/api/mini', $headers)->assertJsonPath('requests.0.share_token', $proposal['token'])
            ->assertJsonPath('requests.0.messages.1.body', "Готово\n\nГотовая смета: https://estimate.example.test/p/".$proposal['token']);
        $this->getJson('/api/proposals/'.$proposal['token'])->assertOk()
            ->assertJsonPath('snapshot.title', 'Сайт')
            ->assertJsonPath('snapshot.total', 3600000);
        $this->get('/api/proposals/'.$proposal['token'].'/pdf')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_retry_and_project_threads_use_explicit_links(): void
    {
        $owner = User::factory()->create();
        config(['miniapp.token' => 'test-bot-token', 'miniapp.owner_id' => $owner->id]);
        $first = ['X-Telegram-Init-Data' => $this->initData(12345)];
        $second = ['X-Telegram-Init-Data' => $this->initData(67890)];
        $payload = ['items' => [['id' => 'audit', 'quantity' => 1]], 'comment' => 'Первое обращение',
            'idempotency_key' => '5d86a7cb-d652-4da2-9b2d-df0ab40af485'];
        $id = $this->postJson('/api/mini/requests', $payload, $first)->assertCreated()->json('id');
        $this->postJson('/api/mini/requests', $payload, $first)->assertCreated()->assertJsonPath('id', $id);
        $this->postJson('/api/mini/requests', array_replace($payload, ['comment' => 'Другая заявка']), $first)
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->assertDatabaseCount('mini_messages', 1);
        $linked = $this->postJson('/api/mini/requests', $payload, $second)->assertCreated()->json('id');
        $this->actingAs($owner);
        $draftId = \Illuminate\Support\Facades\DB::table('mini_requests')->where('id', $linked)->value('draft_id');
        $data = ['title' => 'Проект', 'sender' => 'Подрядчик', 'client' => 'Заказчик', 'discount' => 0,
            'change_type' => 'original', 'lines' => [['name' => 'Работа', 'price' => 100, 'quantity' => 1, 'cost' => '0.00']]];
        $this->postJson('/api/workspace/drafts', $data)->assertSuccessful()->assertJsonPath('data.lines.0.cost', '0.00');
        $unlinked = $this->postJson('/api/proposals', $data)->assertCreated()->json();
        $this->getJson('/api/projects/'.$unlinked['token'])->assertOk()->assertJsonCount(0, 'threads');
        $proposal = $this->postJson('/api/proposals', $data + ['draft_id' => $draftId])->assertCreated()->json();
        $this->getJson('/api/projects/'.$proposal['token'])->assertOk()->assertJsonCount(1, 'threads')
            ->assertJsonPath('threads.0.id', $linked)->assertJsonPath('versions.0.margin.cost', 0);
        $this->getJson('/api/proposals/'.$proposal['token'])->assertOk()->assertJsonMissingPath('snapshot.lines.0.cost');
        $this->postJson('/api/proposals', array_replace($data, ['change_type' => 'additional_work', 'revision_of' => $proposal['id']]))
            ->assertUnprocessable()->assertJsonValidationErrors('revision_of');
        $this->postJson('/api/proposals/'.$proposal['token'].'/accept', ['name' => 'Заказчик'])->assertOk();
        $extra = $this->postJson('/api/proposals', array_replace($data, ['change_type' => 'additional_work', 'revision_of' => $proposal['id']]))
            ->assertCreated()->assertJsonPath('snapshot.change_type', 'additional_work')->json();
        $this->deleteJson('/api/workspace/drafts/'.$draftId)->assertNoContent();
        $this->getJson('/api/projects/'.$extra['token'])->assertOk()->assertJsonCount(2, 'versions')
            ->assertJsonCount(1, 'threads')->assertJsonPath('threads.0.id', $linked);
    }

    private function initData(int $id): string
    {
        $fields = ['auth_date' => now()->timestamp, 'user' => json_encode(['id' => $id, 'first_name' => 'Анна'])];
        $check = "auth_date=".$fields['auth_date']."\nuser=".$fields['user'];
        $fields['hash'] = hash_hmac('sha256', $check, hash_hmac('sha256', 'test-bot-token', 'WebAppData', true));

        return http_build_query($fields);
    }
}
