<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProposalAuditTest extends TestCase
{
    use RefreshDatabase;

    private function publish(array $changes = []): array
    {
        return $this->postJson('/api/proposals', $changes + [
            'title' => 'Project', 'sender' => 'Studio', 'client' => 'Customer',
            'discount' => 0, 'advance_percent' => 50,
            'lines' => [['name' => 'Work', 'price' => 100, 'quantity' => 1]],
        ])->assertCreated()->json();
    }

    public function test_previous_receipt_is_allocated_once_and_can_be_reversed(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $old = $this->publish();
        $oldUrl = '/api/proposals/'.$old['token'];
        $this->postJson($oldUrl.'/accept', ['name' => 'Customer'])->assertOk();
        $payment = ['payment_index' => 0, 'amount' => 3000, 'paid_on' => today()->toDateString(),
            'request_id' => (string) Str::uuid()];
        $receiptId = $this->postJson($oldUrl.'/receipts', $payment)->assertOk()->json('rows.0.id');
        $new = $this->publish(['revision_of' => $old['id']]);
        $url = '/api/proposals/'.$new['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk()
            ->assertJsonPath('payments.requires_reconciliation', true);
        $this->postJson($url.'/reconciliation', ['request_id' => (string) Str::uuid(), 'allocations' => [3001, 0]])
            ->assertUnprocessable();
        $plan = ['request_id' => (string) Str::uuid(), 'allocations' => [2000, 1000]];
        $this->actingAs(User::factory()->create())->postJson($url.'/reconciliation', $plan)->assertNotFound();
        $this->actingAs($owner)->postJson($url.'/reconciliation', $plan)->assertOk()
            ->assertJsonPath('summary.schedule.0.remaining', 3000)->assertJsonPath('summary.schedule.1.remaining', 4000);
        $this->postJson($url.'/reconciliation', $plan)->assertOk();
        $this->assertDatabaseCount('proposal_payment_plans', 1);
        $this->assertDatabaseCount('proposal_receipts', 1);
        $this->getJson($url)->assertJsonPath('payments.remaining', 7000)
            ->assertJsonPath('payments.requires_reconciliation', false);
        $this->getJson('/api/proposals')->assertOk()->assertJsonPath('0.payment_summary.schedule.0.remaining', 3000)
            ->assertJsonPath('0.payment_summary.schedule.1.remaining', 4000);
        $this->getJson('/api/proposal-list')->assertOk()->assertJsonPath('items.0.payment_summary.remaining', 7000);
        $this->postJson($url.'/reconciliation', ['request_id' => (string) Str::uuid(), 'allocations' => []])->assertOk();
        $this->getJson($url)->assertJsonPath('payments.requires_reconciliation', true);
        $this->postJson($url.'/reconciliation', ['request_id' => (string) Str::uuid(), 'allocations' => [1200, 0]])
            ->assertOk()->assertJsonPath('summary.paid', 3000)->assertJsonPath('summary.remaining', 7000);
        $this->getJson($url)->assertJsonPath('payments.remaining', 7000)
            ->assertJsonPath('payments.requires_reconciliation', true);
        $this->postJson($url.'/reconciliation', ['request_id' => (string) Str::uuid(), 'allocations' => [3000, 0]])->assertOk();
        $this->postJson($oldUrl.'/receipts/'.$receiptId.'/void')->assertOk();
        $this->getJson($url)->assertJsonPath('payments.schedule.0.remaining', 5000);
    }

    public function test_unallocated_advance_still_limits_new_receipts_to_the_proposal_balance(): void
    {
        $this->actingAs(User::factory()->create());
        $original = $this->publish();
        $old = '/api/proposals/'.$original['token'];
        $this->postJson($old.'/accept', ['name' => 'Customer'])->assertOk();
        $receipt = fn (int $index, int $amount) => [
            'payment_index' => $index, 'amount' => $amount,
            'paid_on' => today('Europe/Moscow')->toDateString(),
            'request_id' => (string) Str::uuid(),
        ];
        $this->postJson($old.'/receipts', $receipt(0, 3000))->assertOk();

        $revision = $this->publish(['revision_of' => $original['id']]);
        $url = '/api/proposals/'.$revision['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $this->postJson($url.'/receipts', $receipt(0, 4000))->assertOk();
        $this->postJson($url.'/receipts', $receipt(1, 4000))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson($url.'/receipts', $receipt(1, 3000))->assertOk()->assertJsonPath('summary.remaining', 0);
        $this->assertDatabaseCount('proposal_receipts', 3);
    }

    public function test_contact_task_is_owned_and_reopens_or_closes_with_proposal(): void
    {
        $owner = User::factory()->create();
        $item = $this->actingAs($owner)->publish();
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/contact-task', ['state' => 'snoozed'])->assertOk()
            ->assertJsonPath('contact_task.state', 'snoozed');
        $this->getJson('/api/proposals')->assertOk()->assertJsonPath('0.contact_task.state', 'snoozed');
        $this->actingAs(User::factory()->create())->postJson($url.'/contact-task', ['state' => 'done'])->assertNotFound();
        $this->actingAs($owner)->postJson($url.'/contact-task', ['state' => 'open'])->assertOk()
            ->assertJsonPath('contact_task', null);
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $this->postJson($url.'/contact-task', ['state' => 'done'])->assertUnprocessable();
    }

    public function test_test_provider_verifies_amount_and_never_touches_real_receipts(): void
    {
        config(['services.yookassa_test.shop' => '123', 'services.yookassa_test.key' => 'test_example']);
        $item = $this->actingAs(User::factory()->create())->publish();
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $id = (string) Str::uuid();
        $external = (string) Str::uuid();
        $payload = ['id' => $external, 'test' => true, 'metadata' => ['attempt_id' => $id],
            'amount' => ['value' => '50.00', 'currency' => 'RUB']];
        Http::fake([
            'api.yookassa.ru/v3/payments' => Http::response($payload + [
                'status' => 'pending', 'confirmation' => ['confirmation_url' => 'https://yookassa.example.test/checkout'],
            ]),
            'api.yookassa.ru/v3/payments/'.$external => Http::sequence()
                ->push(array_replace($payload, ['amount' => ['value' => '49.00', 'currency' => 'RUB']]) + ['status' => 'succeeded', 'paid' => true])
                ->push($payload + ['status' => 'succeeded', 'paid' => true])
                ->push($payload + ['status' => 'succeeded', 'paid' => true, 'refunded_amount' => ['currency' => 'RUB', 'value' => '20.00']])
                ->push($payload + ['status' => 'succeeded', 'paid' => true, 'refunded_amount' => ['currency' => 'RUB', 'value' => '50.00']])
                ->push($payload + ['status' => 'succeeded', 'paid' => true, 'refunded_amount' => ['currency' => 'RUB', 'value' => '20.00']]),
        ]);
        Http::preventStrayRequests();
        $creation = ['request_id' => $id, 'remaining' => 5000];
        $this->postJson($url.'/provider-payments/0', $creation)->assertOk()->assertJsonPath('provider_payments.0.status', 'pending');
        $this->postJson($url.'/provider-payments/0', $creation)->assertOk();
        $sync = $url.'/provider-payments/'.$id.'/sync';
        $this->postJson($sync)->assertOk()->assertJsonPath('provider_payments.0.status', 'review');
        $callback = ['event' => 'payment.succeeded', 'object' => ['id' => $external, 'amount' => ['value' => '0.01']]];
        $this->postJson('/api/payments/yookassa/test', $callback)->assertOk();
        $this->postJson('/api/payments/yookassa/test', $callback)->assertOk();
        $this->getJson($url.'/provider-payments/'.$id)->assertOk()->assertExactJson(['status' => 'recorded']);
        $this->getJson('/api/proposals/'.str_repeat('f', 64).'/provider-payments/'.$id)->assertNotFound();
        $this->getJson($url.'/receipts')->assertOk()->assertJsonPath('summary.paid', 0);
        $refund = ['event' => 'refund.succeeded', 'object' => ['payment_id' => $external]];
        $this->postJson($sync)->assertOk()->assertJsonPath('provider_payments.0.refunded_amount', 2000);
        $this->getJson($url.'/provider-payments/'.$id)->assertExactJson(['status' => 'partially_refunded']);
        $this->postJson('/api/payments/yookassa/test', $refund)->assertOk();
        $this->postJson('/api/payments/yookassa/test', $refund)->assertOk();
        $this->getJson($url.'/provider-payments/'.$id)->assertExactJson(['status' => 'refunded']);
        Http::assertSentCount(6);
        $this->assertDatabaseCount('proposal_provider_payments', 1);
        $this->assertDatabaseCount('proposal_receipts', 0);
    }

    public function test_scheduler_rechecks_pending_test_payment_and_handles_cancellation(): void
    {
        config(['services.yookassa_test.shop' => '123', 'services.yookassa_test.key' => 'test_example']);
        $item = $this->actingAs(User::factory()->create())->publish();
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $id = (string) Str::uuid();
        $external = (string) Str::uuid();
        \Illuminate\Support\Facades\DB::table('proposal_provider_payments')->insert([
            'id' => $id, 'external_id' => $external, 'proposal_id' => $item['id'], 'payment_index' => 0,
            'amount' => 5000, 'status' => 'pending', 'created_at' => now(),
        ]);
        Http::fake(['api.yookassa.ru/v3/payments/'.$external => Http::response([
            'id' => $external, 'test' => true, 'status' => 'canceled', 'metadata' => ['attempt_id' => $id],
            'amount' => ['value' => '50.00', 'currency' => 'RUB'],
        ])]);
        Http::preventStrayRequests();
        $this->artisan('estimate:sync-test-payments')->assertSuccessful();
        $this->artisan('estimate:sync-test-payments')->assertSuccessful();
        $this->getJson($url.'/provider-payments/'.$id)->assertOk()->assertExactJson(['status' => 'cancelled']);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('proposal_receipts', 0);
    }

    public function test_confirmed_test_payment_for_replaced_proposal_requires_review(): void
    {
        config(['services.yookassa_test.shop' => '123', 'services.yookassa_test.key' => 'test_example']);
        $item = $this->actingAs(User::factory()->create())->publish();
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $id = (string) Str::uuid();
        $external = (string) Str::uuid();
        \Illuminate\Support\Facades\DB::table('proposal_provider_payments')->insert([
            'id' => $id, 'external_id' => $external, 'proposal_id' => $item['id'], 'payment_index' => 0,
            'amount' => 5000, 'status' => 'pending', 'created_at' => now(),
        ]);
        $this->publish(['revision_of' => $item['id']]);
        Http::fake(['api.yookassa.ru/v3/payments/'.$external => Http::response([
            'id' => $external, 'test' => true, 'status' => 'succeeded', 'paid' => true, 'metadata' => ['attempt_id' => $id],
            'amount' => ['value' => '50.00', 'currency' => 'RUB'],
        ])]);
        Http::preventStrayRequests();
        $this->postJson('/api/payments/yookassa/test', ['event' => 'payment.succeeded', 'object' => ['id' => $external]])->assertOk();
        $this->getJson($url.'/provider-payments/'.$id)->assertExactJson(['status' => 'review']);
        $this->getJson($url.'/receipts')->assertJsonPath('provider_payments.0.review_reason', 'stale_proposal');
        $this->assertDatabaseCount('proposal_receipts', 0);
    }

    public function test_invoice_draft_is_owner_only_current_and_covers_only_the_balance(): void
    {
        $owner = User::factory()->create();
        $contact = ['sender_details' => 'ИНН 7700000000, расчётный счёт 00000000000000000000',
            'lines' => [['name' => 'Подготовка проекта', 'price' => '100.44', 'quantity' => 1]]];
        $item = $this->actingAs($owner)->publish($contact);
        $url = '/api/proposals/'.$item['token'];
        $this->get($url.'/invoice-draft')->assertNotFound();
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $receipt = ['payment_index' => 0, 'amount' => 5000,
            'paid_on' => today('Europe/Moscow')->toDateString(), 'request_id' => (string) Str::uuid()];
        $this->postJson($url.'/receipts', $receipt)->assertOk()
            ->assertJsonPath('summary.remaining', 5044)->assertJsonPath('invoice_draft_available', true);
        $this->actingAs(User::factory()->create())->get($url.'/invoice-draft')->assertNotFound();
        $pdf = $this->actingAs($owner)->get($url.'/invoice-draft')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        if ($path = getenv('ESTIMATE_PDF_QA')) {
            file_put_contents($path, $pdf->getContent());
        }
        $this->publish($contact + ['revision_of' => $item['id']]);
        $this->getJson($url.'/invoice-draft')->assertUnprocessable();
    }

    public function test_payment_exceptions_lists_only_own_review_attempts_and_paginates(): void
    {
        $this->getJson('/api/payment-exceptions')->assertUnauthorized();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $item = $this->actingAs($owner)->publish();
        $foreign = $this->actingAs($other)->publish();
        $rows = [];
        foreach (array_merge(array_fill(0, 26, $item['id']), [$foreign['id']]) as $proposal) {
            $rows[] = ['id' => (string) Str::uuid(), 'proposal_id' => $proposal, 'amount' => 5000, 'payment_index' => 0,
                'status' => 'review', 'review_reason' => 'changed_balance', 'created_at' => now()];
        }
        $rows[] = array_replace($rows[0], ['id' => (string) Str::uuid(), 'status' => 'pending']);
        \Illuminate\Support\Facades\DB::table('proposal_provider_payments')->insert($rows);
        $this->actingAs($owner)->getJson('/api/payment-exceptions')->assertOk()->assertJsonCount(25, 'items')
            ->assertJsonPath('items.0.proposal_id', $item['id'])->assertJsonPath('has_more', true);
        $this->getJson('/api/payment-exceptions?page=2')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.review_reason', 'changed_balance')->assertJsonPath('has_more', false);
    }

    public function test_issued_invoice_keeps_amount_and_number_and_can_be_replaced(): void
    {
        $owner = User::factory()->create();
        $item = $this->actingAs($owner)->publish(['sender_details' => 'Реквизиты']);
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $data = ['request_id' => (string) Str::uuid(), 'remaining' => 10000];
        $invoice = $this->postJson($url.'/invoices', $data)->assertOk()->json('invoices.0');
        $this->postJson($url.'/invoices', $data)->assertOk()->assertJsonCount(1, 'invoices');
        $this->postJson($url.'/invoices', ['request_id' => (string) Str::uuid(), 'remaining' => 10000])->assertConflict();
        $this->postJson($url.'/receipts', [
            'payment_index' => 0, 'amount' => 1000, 'paid_on' => today('Europe/Moscow')->toDateString(),
            'request_id' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('invoices.0.amount', 10000)->assertJsonPath('summary.remaining', 9000);
        $download = $url.'/invoices/'.$invoice['id'];
        $this->actingAs(User::factory()->create())->get($download)->assertNotFound();
        $this->actingAs($owner)->get($download)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="'.strtolower($invoice['number']).'.pdf"');
        $this->postJson($download.'/cancel')->assertOk();
        $this->postJson($url.'/invoices', ['request_id' => (string) Str::uuid(), 'remaining' => 10000])->assertConflict();
        $this->postJson($url.'/invoices', ['request_id' => (string) Str::uuid(), 'remaining' => 9000])
            ->assertOk()->assertJsonCount(2, 'invoices')->assertJsonPath('invoices.0.amount', 9000);
        $this->get($download)->assertOk();
    }

    public function test_bank_import_previews_matching_and_duplicate_rows_and_is_atomic(): void
    {
        $owner = User::factory()->create();
        $item = $this->actingAs($owner)->publish(['sender_details' => 'Реквизиты']);
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $invoice = $this->postJson($url.'/invoices', ['request_id' => (string) Str::uuid(), 'remaining' => 10000])
            ->assertOk()->json('invoices.0.number');
        $today = today('Europe/Moscow')->toDateString();
        $text = "id;date;amount;invoice\na-1;$today;42,37;$invoice\na-1;$today;42,37;$invoice\nb-1;$today;20;INV-999999\nc-1;$today;30;\n";
        $file = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('bank.csv', $text);
        $inspect = fn () => $this->post($url.'/bank-receipts/inspect', ['file' => $file()], ['Accept' => 'application/json']);
        $preview = $inspect()->assertOk()->assertJsonPath('rows.0.status', 'ready')
            ->assertJsonPath('rows.0.amount', 4237)->assertJsonPath('rows.1.status', 'duplicate')
            ->assertJsonPath('rows.2.status', 'other_invoice')->json();
        $apply = fn (array $lines, ?string $checksum = null) => $this->post($url.'/bank-receipts/apply', [
            'file' => $file(), 'checksum' => $checksum ?? $preview['checksum'],
            'selection' => json_encode(array_map(fn ($line) => ['line' => $line, 'payment_index' => 0], $lines)),
        ], ['Accept' => 'application/json']);
        $apply([2], str_repeat('0', 64))->assertConflict();
        $apply([2, 4])->assertUnprocessable();
        $apply([2, 5])->assertUnprocessable();
        $this->assertDatabaseCount('proposal_receipts', 0);
        $apply([2])->assertOk()->assertJsonPath('summary.paid', 4237);
        $apply([2])->assertOk()->assertJsonPath('summary.paid', 4237);
        $inspect()->assertOk()->assertJsonPath('rows.0.status', 'duplicate');
        $this->actingAs(User::factory()->create());
        $inspect()->assertNotFound();
        $this->assertDatabaseCount('proposal_receipts', 1);
    }

    public function test_bank_import_flags_a_date_with_binary_data_and_keeps_other_rows(): void
    {
        $item = $this->actingAs(User::factory()->create())->publish();
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $today = today('Europe/Moscow')->toDateString();
        $contents = "id;date;amount;invoice\na-1;2026-\0-01;50;\na-2;$today;50;\n";
        $this->post($url.'/bank-receipts/inspect', [
            'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('bank.csv', $contents),
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('rows.0.status', 'invalid')->assertJsonPath('rows.1.status', 'ready');
        $this->assertDatabaseCount('proposal_receipts', 0);
    }

    public function test_service_sets_are_reusable_private_workspace_records(): void
    {
        $owner = User::factory()->create();
        $entry = $this->actingAs($owner)->postJson('/api/workspace/service_sets', [
            'name' => 'Аудит', 'lines' => [['name' => 'Разбор', 'price' => '500.22', 'quantity' => 2, 'unit' => 'ч.']],
        ])->assertOk()->assertJsonPath('data.lines.0.price', '500.22')->json();
        $this->getJson('/api/workspace/service_sets')->assertOk()->assertJsonPath('0.id', $entry['id']);
        $this->actingAs(User::factory()->create())->getJson('/api/workspace/service_sets')->assertExactJson([]);
        $this->deleteJson('/api/workspace/service_sets/'.$entry['id'])->assertNotFound();
        $this->actingAs($owner)->deleteJson('/api/workspace/service_sets/'.$entry['id'])->assertNoContent();
        $this->getJson('/api/workspace/service_sets')->assertExactJson([]);
    }

    public function test_invoice_share_is_separate_revocable_and_tracks_current_balance(): void
    {
        $this->freezeSecond();
        $owner = User::factory()->create();
        $item = $this->actingAs($owner)->publish(['sender_details' => 'Private bank details']);
        $path = '/api/proposals/'.$item['token'];
        $this->postJson($path.'/accept', ['name' => 'Customer'])->assertOk();
        $invoice = $this->postJson($path.'/invoices', ['request_id' => (string) Str::uuid(), 'remaining' => 10000])
            ->assertOk()->json('invoices.0.id');
        $ownerPath = $path.'/invoices/'.$invoice;
        $first = $this->postJson($ownerPath.'/share')->assertOk()->json('url');
        $second = $this->postJson($ownerPath.'/share')->assertOk()->json('url');
        $this->get($first)->assertGone();
        $this->get($first.'/pdf')->assertGone();
        $this->postJson($path.'/receipts', ['request_id' => (string) Str::uuid(), 'payment_index' => 0,
            'amount' => 1234, 'paid_on' => today('Europe/Moscow')->toDateString()])->assertOk();
        $this->actingAs(User::factory()->create())->get($ownerPath)->assertNotFound();
        $this->get($second)->assertOk()->assertSee('100,00 руб.')->assertSee('87,66 руб.')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee('Private bank details');
        $this->get($second.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson($path)->assertJsonMissingPath('invoices');
        $this->deleteJson($ownerPath.'/share')->assertNotFound();
        $this->actingAs($owner)->deleteJson($ownerPath.'/share')->assertNoContent();
        $this->get($second)->assertGone();
        $third = $this->postJson($ownerPath.'/share')->assertOk()->json('url');
        $this->publish(['revision_of' => $item['id']]);
        $this->get($third)->assertGone();
        $this->get($third.'/pdf')->assertGone();
    }

    public function test_invoice_link_expires_for_both_page_and_pdf(): void
    {
        $this->freezeSecond();
        $item = $this->actingAs(User::factory()->create())->publish(['sender_details' => 'Bank details']);
        $path = '/api/proposals/'.$item['token'];
        $this->postJson($path.'/accept', ['name' => 'Customer'])->assertOk();
        $invoice = $this->postJson($path.'/invoices', ['request_id' => (string) Str::uuid(), 'remaining' => 10000])
            ->assertOk()->json('invoices.0.id');
        $link = $this->postJson($path.'/invoices/'.$invoice.'/share')->assertOk()->json('url');
        $this->travel(29)->days();
        $this->get($link)->assertOk();
        $this->travel(1)->days();
        $this->get($link)->assertGone()->assertSee('Срок ссылки истёк');
        $this->get($link.'/pdf')->assertGone();
    }

    public function test_batch_bank_import_matches_multiple_owner_invoices_and_can_be_replayed(): void
    {
        $owner = User::factory()->create();
        $makeInvoice = function () {
            $item = $this->publish(['sender_details' => 'Bank details']);
            $url = '/api/proposals/'.$item['token'];
            $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();

            return $this->postJson($url.'/invoices', ['request_id' => (string) Str::uuid(), 'remaining' => 10000])
                ->assertOk()->json('invoices.0.number');
        };
        $this->actingAs($owner);
        $first = $makeInvoice();
        $second = $makeInvoice();
        $this->actingAs(User::factory()->create());
        $foreign = $makeInvoice();
        $this->actingAs($owner);
        $date = today('Europe/Moscow')->toDateString();
        $text = "id;date;amount;invoice\na-1;$date;42,37;$first\na-2;$date;22,05;$second\nc-1;$date;30;$foreign\nd-1;$date;10;\n";
        $file = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('bank.csv', $text);
        $preview = $this->post('/api/bank-receipts/inspect', ['file' => $file()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('rows.0.status', 'ready')->assertJsonPath('rows.1.status', 'ready')
            ->assertJsonPath('rows.2.status', 'other_invoice')->assertJsonPath('rows.3.status', 'missing_invoice')
            ->assertJsonMissingPath('rows.2.proposal')->json();
        $apply = fn (array $lines) => $this->post('/api/bank-receipts/apply', [
            'file' => $file(), 'checksum' => $preview['checksum'],
            'selection' => json_encode(array_map(fn ($line) => ['line' => $line, 'payment_index' => 0], $lines)),
        ], ['Accept' => 'application/json']);
        $apply([2,4])->assertUnprocessable();
        $this->assertDatabaseCount('proposal_receipts', 0);
        $apply([2,3])->assertOk()->assertJsonPath('recorded', 2);
        $apply([2,3])->assertOk()->assertJsonPath('recorded', 0);
        $this->assertDatabaseCount('proposal_receipts', 2);
    }



    public function test_receipt_register_filters_by_owner_and_date_and_escapes_spreadsheet_formulas(): void
    {
        $this->freezeSecond();
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $item = $this->publish();
        $date = today('Europe/Moscow')->toDateString();
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $receipt = ['request_id' => (string) Str::uuid(), 'payment_index' => 0, 'amount' => 1234,
            'paid_on' => $date, 'reference' => '=1+2'];
        $record = $this->postJson($url.'/receipts', $receipt)->assertOk()->json('rows.0.id');
        $this->postJson($url.'/receipts/'.$record.'/void')->assertOk();
        $this->postJson($url.'/receipts', array_replace($receipt, [
            'request_id' => (string) Str::uuid(), 'paid_on' => today('Europe/Moscow')->subDay()->toDateString(),
            'reference' => 'Out of period',
        ]))->assertOk();
        \Illuminate\Support\Facades\DB::table('proposal_provider_payments')->insert([
            'id' => (string) Str::uuid(), 'proposal_id' => $item['id'], 'payment_index' => 0,
            'amount' => 9999, 'status' => 'recorded', 'created_at' => now(),
        ]);
        $foreign = $this->actingAs(User::factory()->create())->publish();
        $other = '/api/proposals/'.$foreign['token'];
        $this->postJson($other.'/accept', ['name' => 'Customer'])->assertOk();
        $this->postJson($other.'/receipts', array_replace($receipt, [
            'request_id' => (string) Str::uuid(), 'reference' => 'Other workspace',
        ]))->assertOk();

        $csv = $this->actingAs($owner)->get('/api/receipt-register.csv?from='.$date.'&to='.$date)
            ->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("12,34;Аннулировано;'=1+2", $csv);
        $this->assertStringNotContainsString('Out of period', $csv);
        $this->assertStringNotContainsString('Other workspace', $csv);
        $this->assertStringNotContainsString('99,99', $csv);
        $this->getJson('/api/receipt-register.csv?from=2020-01-01&to='.$date)->assertUnprocessable();
    }

    public function test_invoice_email_retries_preserve_previous_link_and_reminder_uses_current_balance(): void
    {
        $this->freezeSecond();
        config(['mail.default' => 'array']);
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $item = $this->publish(['sender_details' => 'Bank details']);
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $invoice = $this->postJson($url.'/invoices', ['request_id' => (string) Str::uuid(), 'remaining' => 10000])
            ->assertOk()->json('invoices.0.id');
        $endpoint = $url.'/invoices/'.$invoice;
        $firstLink = $this->postJson($endpoint.'/share')->assertOk()->json('url');

        $payload = ['email' => 'invoice@example.test', 'kind' => 'invoice', 'request_id' => (string) Str::uuid()];
        $this->actingAs(User::factory()->create())->postJson($endpoint.'/email', $payload)->assertNotFound();
        $this->actingAs($owner)->postJson($endpoint.'/email', $payload)->assertAccepted()->assertJsonPath('status', 'sent');
        $this->postJson($endpoint.'/email', $payload)->assertAccepted();
        $this->postJson($endpoint.'/email', array_replace($payload, ['email' => 'different@example.test']))->assertConflict();
        $this->assertDatabaseCount('invoice_email_attempts', 1);
$this->get($firstLink)->assertOk();
        $messages = \Illuminate\Support\Facades\Mail::mailer()->getSymfonyTransport();
        if ($messages instanceof \Illuminate\Mail\Transport\ArrayTransport) {
            $body = $messages->messages()->last()->getOriginalMessage()->getTextBody();
            preg_match('~(/invoice/[a-f0-9]{64})~', $body, $link);
            $this->assertNotEmpty($link[1]);
            $newLink = $this->postJson($endpoint.'/share')->assertOk()->json('url');
            $this->get($firstLink)->assertGone();
            $this->get($newLink)->assertOk();
            $this->get($link[1])->assertOk();
            $this->get($link[1].'/pdf')->assertOk();
        }

        $this->postJson($url.'/receipts', ['request_id' => (string) Str::uuid(), 'amount' => 1250,
            'payment_index' => 0, 'paid_on' => today('Europe/Moscow')->toDateString()])->assertOk();
        $this->postJson($endpoint.'/email', ['email' => 'reminder@example.test', 'kind' => 'reminder',
            'request_id' => (string) Str::uuid()])->assertAccepted()->assertJsonPath('status', 'sent');
        $this->postJson($endpoint.'/email', ['email' => 'another@example.test', 'kind' => 'reminder',
            'request_id' => (string) Str::uuid()])->assertTooManyRequests()->assertHeader('Retry-After', '86400');
        $this->travel(24)->hours();
        $this->postJson($endpoint.'/email', ['email' => 'another@example.test', 'kind' => 'reminder',
            'request_id' => (string) Str::uuid()])->assertAccepted();
        $this->getJson($url.'/receipts')->assertOk()->assertJsonPath('invoices.0.email_status', 'sent')
            ->assertJsonPath('invoices.0.reminder_status', 'sent');
    }

    public function test_revoked_invoice_link_cancels_queued_mail_without_smtp(): void
    {
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\SendInvoiceEmail::class]);
        \Illuminate\Support\Facades\Mail::shouldReceive('raw')->never();
        $this->actingAs(User::factory()->create());
        $item = $this->publish(['sender_details' => 'Bank details']);
        $url = '/api/proposals/'.$item['token'];
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $invoice = $this->postJson($url.'/invoices', ['request_id' => (string) Str::uuid(), 'remaining' => 10000])
            ->assertOk()->json('invoices.0.id');
        $endpoint = $url.'/invoices/'.$invoice;
        $this->postJson($endpoint.'/email', ['email' => 'invoice@example.test', 'kind' => 'reminder',
            'request_id' => (string) Str::uuid()])->assertAccepted()->assertJsonPath('status', 'queued');
        $this->deleteJson($endpoint.'/share')->assertNoContent();

        $job = \Illuminate\Support\Facades\Bus::dispatched(\App\Jobs\SendInvoiceEmail::class)->first();
        $job->handle();
        $job->handle();
        $this->assertDatabaseHas('invoice_email_attempts', ['id' => $job->attemptId, 'status' => 'cancelled']);
    }

    public function test_insights_filter_by_owner_and_cohort_and_median_for_real_receipts(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(8, 0));
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $first = $this->publish();
        $second = $this->publish();
        $this->actingAs(User::factory()->create())->publish();
        $this->travel(2)->hours();
        $this->postJson('/api/proposals/'.$first['token'].'/view')->assertNoContent();
        $this->actingAs($owner);
        $url = '/api/proposals/'.$first['token'];
        $this->postJson($url.'/changes', ['comment' => 'Review'])->assertOk();
        $this->travel(2)->hours();
        $this->postJson($url.'/accept', ['name' => 'Customer'])->assertOk();
        $this->postJson($url.'/receipts', ['request_id' => (string) Str::uuid(), 'amount' => 1000,
            'payment_index' => 0, 'paid_on' => today('Europe/Moscow')->toDateString()])->assertOk();
        \Illuminate\Support\Facades\DB::table('proposal_provider_payments')->insert([
            'id' => (string) Str::uuid(), 'proposal_id' => $second['id'], 'payment_index' => 0,
            'amount' => 5000, 'status' => 'recorded', 'created_at' => now(),
        ]);
        $this->getJson('/api/proposal-insights?from=2026-12-04&to=2026-12-04')->assertOk()
            ->assertJsonPath('issued', 2)->assertJsonPath('stages.opened.count', 1)
            ->assertJsonPath('stages.opened.median_minutes', 120)
            ->assertJsonPath('stages.responded.median_minutes', 120)
            ->assertJsonPath('stages.receipt.count', 1)->assertJsonPath('stages.receipt.median_minutes', 240);
        $this->getJson('/api/proposal-insights?from=2026-12-03&to=2026-12-03')->assertOk()
            ->assertJsonPath('issued', 0)->assertJsonPath('stages.responded.median_minutes', null);
    }

    public function test_operations_lists_only_owner_attempts_and_reports_scheduler_and_worker(): void
    {
        $this->freezeTime();
        config(['queue.default' => 'database']);
        \Illuminate\Support\Facades\Bus::fake();
        $this->getJson('/api/estimate-operations')->assertUnauthorized();
        $owner = User::factory()->create();
        $item = $this->actingAs($owner)->publish();
        $this->postJson('/api/proposals/'.$item['token'].'/email', ['email' => 'customer@example.test', 'request_id' => (string) Str::uuid()])->assertAccepted();
        $this->artisan('estimate:check-worker')->assertSuccessful();
        $this->artisan('estimate:check-worker')->assertSuccessful();
        \Illuminate\Support\Facades\Bus::assertDispatchedTimes(\App\Jobs\EstimateWorkerCheck::class, 1);
        (new \App\Jobs\EstimateWorkerCheck)->handle();
        $this->getJson('/api/estimate-operations')->assertOk()->assertJsonCount(1, 'mail')
            ->assertJsonPath('mail.0.proposal_id', $item['id'])->assertJsonPath('mail.0.status', 'queued')
            ->assertJsonPath('scheduler_checked_at', now()->toDateTimeString())
            ->assertJsonPath('worker_checked_at', now()->toDateTimeString());
        $this->actingAs(User::factory()->create())->getJson('/api/estimate-operations')->assertOk()->assertJsonCount(0, 'mail');
    }
}
