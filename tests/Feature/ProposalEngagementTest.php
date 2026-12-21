<?php

namespace Tests\Feature;

use App\Jobs\SendProposalEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProposalEngagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_feedback_and_payment_details_follow_the_proposal_lifecycle(): void
    {
        Bus::fake([SendProposalEmail::class]);
        $owner = User::factory()->create();
        $input = ['title' => 'Catalogue', 'sender' => 'Studio', 'client' => 'Customer',
            'sender_details' => 'Payment details', 'discount' => 0,
            'lines' => [['name' => 'Design', 'price' => 100, 'quantity' => 1]]];
        $proposal = $this->actingAs($owner)->postJson('/api/proposals', $input)->assertCreated()->json();
        $url = '/api/proposals/'.$proposal['token'];

        $this->postJson($url.'/view')->assertNoContent();
        $this->assertDatabaseHas('proposals', ['id' => $proposal['id'], 'first_viewed_at' => null]);
        $email = ['email' => 'customer@example.test', 'request_id' => (string) Str::uuid()];
        $this->postJson($url.'/email', $email)->assertAccepted();
        $this->postJson($url.'/email', $email)->assertAccepted()->assertJsonPath('status', 'queued');
        $this->postJson($url.'/email', array_replace($email, ['email' => 'different@example.test']))->assertConflict();
        Bus::assertDispatched(SendProposalEmail::class, fn ($job) => $job->recipient === $email['email']);
        Bus::assertDispatchedTimes(SendProposalEmail::class, 1);
        $this->assertDatabaseCount('proposal_email_attempts', 1);
        $this->getJson('/api/proposal-list')->assertOk()->assertJsonPath('items.0.email_status', 'queued');
        $job = Bus::dispatched(SendProposalEmail::class)->first();
        $job->failed(new \RuntimeException('Test transport failure'));
        $this->getJson('/api/proposal-list')->assertOk()->assertJsonPath('items.0.email_status', 'failed');
        $this->actingAs(User::factory()->create())->postJson($url.'/email', $email)->assertNotFound();
        $this->postJson($url.'/view')->assertNoContent();
        $this->getJson($url)->assertJsonMissingPath('payments')->assertJsonMissingPath('first_viewed_at');
        $this->assertDatabaseMissing('proposals', ['id' => $proposal['id'], 'first_viewed_at' => null]);

        $this->postJson($url.'/changes', ['comment' => 'Change the quantity'])->assertOk();
        $followup = ['comment' => 'Use two units', 'positions' => [['index' => 0, 'comment' => 'Two units']]];
        $this->postJson($url.'/changes', $followup)->assertOk()->assertJsonCount(1, 'change_followups');
        $this->postJson($url.'/changes', $followup)->assertOk()->assertJsonCount(1, 'change_followups')
            ->assertJsonPath('revision_comment', 'Change the quantity');

        $input['lines'][0]['quantity'] = 2;
        $version = $this->actingAs($owner)->postJson('/api/proposals', $input + ['revision_of' => $proposal['id']])
            ->assertCreated()->json();
        $url = '/api/proposals/'.$version['token'];
        $this->getJson($url)->assertJsonPath('comparison.line_changes.0.kind', 'changed');
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk()->assertJsonPath('payments.remaining', 20000);

        $checkout = ['url' => 'https://payments.example.test/checkout', 'remaining' => 20000];
        $this->postJson($url.'/payment-links/0', $checkout)->assertNoContent();
        $this->getJson($url)->assertJsonPath('payments.schedule.0.checkout_url', $checkout['url']);
        $this->get($url.'/payment-document/0')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->postJson($url.'/receipts', [
            'payment_index' => 0, 'amount' => 5000, 'paid_on' => today('Europe/Moscow')->toDateString(),
            'request_id' => (string) Str::uuid(),
        ])->assertOk();
        $this->getJson($url)->assertJsonPath('payments.remaining', 15000)
            ->assertJsonMissingPath('payments.schedule.0.checkout_url');
        $this->postJson($url.'/payment-links/0', $checkout)->assertConflict();
    }

    public function test_mail_worker_cancels_when_a_new_revision_was_published_after_queuing(): void
    {
        Bus::fake([SendProposalEmail::class]);
        \Illuminate\Support\Facades\Mail::shouldReceive('raw')->never();
        $this->actingAs(User::factory()->create());
        $input = ['title' => 'Catalogue', 'sender' => 'Studio', 'client' => 'Customer', 'discount' => 0,
            'lines' => [['name' => 'Design', 'price' => 100, 'quantity' => 1]]];
        $proposal = $this->postJson('/api/proposals', $input)->assertCreated()->json();
        $this->postJson('/api/proposals/'.$proposal['token'].'/email', ['email' => 'customer@example.test', 'request_id' => (string) Str::uuid()])->assertAccepted();
        $job = Bus::dispatched(SendProposalEmail::class)->first();
        $this->postJson('/api/proposals', $input + ['revision_of' => $proposal['id']])->assertCreated();

        $job->handle();

        $this->assertDatabaseHas('proposal_email_attempts', ['id' => $job->attemptId, 'status' => 'cancelled']);
    }

    public function test_email_timestamp_survives_replay_and_measures_time_to_real_receipt(): void
    {
        $this->freezeSecond();
        $owner = User::factory()->create();
        $proposal = $this->actingAs($owner)->postJson('/api/proposals', [
            'title' => 'Catalogue', 'sender' => 'Studio', 'client' => 'Customer', 'discount' => 0,
            'lines' => [['name' => 'Design', 'price' => 100, 'quantity' => 1]],
        ])->assertCreated()->json();
        $url = '/api/proposals/'.$proposal['token'];
        $this->travel(15)->minutes();
        $this->postJson($url.'/email', ['email' => 'customer@example.test', 'request_id' => (string) Str::uuid()])->assertAccepted();
        $attempt = \Illuminate\Support\Facades\DB::table('proposal_email_attempts')->first();
        $this->assertSame('sent', $attempt->status);
        $this->assertSame(now()->toDateTimeString(), $attempt->sent_at);
        $this->travel(30)->minutes();
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $receipt = ['request_id' => (string) Str::uuid(), 'amount' => 1000, 'payment_index' => 0,
            'paid_on' => today('Europe/Moscow')->toDateString()];
        $this->postJson($url.'/receipts', $receipt)->assertOk();
        $this->postJson($url.'/receipts', $receipt)->assertOk();
        $this->assertDatabaseCount('proposal_receipts', 1);
        $this->getJson('/api/proposal-insights')->assertOk()
            ->assertJsonPath('stages.receipt.median_minutes', 45)
            ->assertJsonPath('receipt_after_email', ['sent' => 1, 'count' => 1, 'median_minutes' => 30]);
        $this->postJson('/api/proposals', [
            'title' => 'Revision', 'sender' => 'Studio', 'client' => 'Customer', 'discount' => 0,
            'lines' => [['name' => 'Design', 'price' => 100, 'quantity' => 1]], 'revision_of' => $proposal['id'],
        ])->assertCreated();
        (new SendProposalEmail($proposal['id'], 'customer@example.test', $attempt->id))->handle();
        $this->assertDatabaseHas('proposal_email_attempts', [
            'id' => $attempt->id, 'status' => 'sent', 'sent_at' => $attempt->sent_at,
        ]);
    }
}
