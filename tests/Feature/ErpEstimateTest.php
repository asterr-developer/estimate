<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErpEstimateTest extends TestCase
{
    use RefreshDatabase;

    public function test_erp_exports_only_accepted_estimates_for_the_configured_owner(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $token = str_repeat('x', 40);
        config(['services.erp_estimates.token' => $token, 'services.erp_estimates.owner_id' => $owner->id]);
        $headers = ['Authorization' => 'Bearer '.$token];
        $payload = [
            'title' => 'Групповая заявка', 'client' => 'Тестовая компания',
            'sender' => 'Подрядчик', 'discount' => 0,
            'lines' => [['name' => 'Работа', 'quantity' => 2, 'price' => '125.50']],
        ];

        $foreign = $this->actingAs($other)->postJson('/api/proposals', $payload)->assertCreated()->json();
        $this->postJson('/api/proposals/'.$foreign['token'].'/accept', ['name' => 'Клиент'])->assertOk();
        $proposal = $this->actingAs($owner)->postJson('/api/proposals', $payload)->assertCreated()->json();
        $this->getJson('/api/erp/v1/estimates')->assertUnauthorized();
        $this->getJson('/api/erp/v1/estimates', $headers)->assertOk()->assertJsonCount(0, 'estimates');
        $this->postJson('/api/proposals/'.$proposal['token'].'/accept', ['name' => 'Клиент'])->assertOk();
        $this->getJson('/api/erp/v1/estimates', $headers)->assertOk()
            ->assertJsonCount(1, 'estimates')
            ->assertJsonPath('estimates.0.total_minor', 25100)
            ->assertJsonPath('estimates.0.lines.0.amount_minor', 25100)
            ->assertDontSee($proposal['token']);
    }
}