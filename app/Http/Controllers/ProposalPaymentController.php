<?php

namespace App\Http\Controllers;

use App\Support\InvoiceShare;
use App\Support\ProposalAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Support\ProposalPaymentHistory;

final class ProposalPaymentController extends Controller
{
    public function receipts(Request $request, string $token)
    {
        $proposal = ProposalAccess::owned($request, $token);
        $rows = DB::table('proposal_receipts')->where('proposal_id', $proposal->id)->orderByDesc('id')
            ->get(['id', 'payment_index', 'amount', 'paid_on', 'reference', 'voided_at']);
        $paid = $rows->whereNull('voided_at')->groupBy('payment_index')->map(fn ($group) => $group->sum('amount'))->all();

        $snapshot = ProposalAccess::snapshot($proposal);
        $reconciliation = ProposalPaymentHistory::reconciliation($proposal, $snapshot);
        $summary = ProposalPaymentHistory::paymentSummary($snapshot, ProposalPaymentHistory::apply($paid, $reconciliation['allocations']));
        if ($reconciliation['pending']) {
            $summary['paid'] += $reconciliation['previous'] - array_sum($reconciliation['allocations']);
            $summary['remaining'] = max(0, $snapshot['total'] - $summary['paid']);
        }
        $canReconcile = $proposal->accepted_at && !$proposal->archived_at && !ProposalAccess::replacement($proposal, $snapshot);
        $summary['checkout_available'] = $canReconcile && !$reconciliation['pending'];
        $reconciliation['editable'] = (bool) $canReconcile;

        return response()->json([
            'rows' => $rows,
            'invoices' => DB::table('proposal_invoices')->where('proposal_id', $proposal->id)->latest('id')
                ->select(['id', 'issued_on', 'summary', 'cancelled_at'])->addSelect([
                    'shared_at' => InvoiceShare::active()->select('created_at')->whereColumn('invoice_id', 'proposal_invoices.id')->latest('id')->limit(1),
                    'manual_shared_at' => InvoiceShare::manual(InvoiceShare::active())->select('created_at')
                        ->whereColumn('invoice_id', 'proposal_invoices.id')->latest('id')->limit(1),
                ])
                ->addSelect([
                    'email_status' => DB::table('invoice_email_attempts')->select('status')->whereColumn('invoice_id', 'proposal_invoices.id')
                        ->where('kind', 'invoice')->latest('id')->limit(1),
                    'reminder_status' => DB::table('invoice_email_attempts')->select('status')->whereColumn('invoice_id', 'proposal_invoices.id')
                        ->where('kind', 'reminder')->latest('id')->limit(1),
                ])
                ->get()->map(fn ($invoice) => [
                    'id' => $invoice->id, 'number' => ProposalInvoiceController::number($invoice->id), 'issued_on' => $invoice->issued_on,
                    'amount' => json_decode($invoice->summary, true, flags: JSON_THROW_ON_ERROR)['remaining'],
                    'cancelled_at' => $invoice->cancelled_at, 'shared_at' => $invoice->shared_at,
                    'manual_shared_at' => $invoice->manual_shared_at, 'email_status' => $invoice->email_status, 'reminder_status' => $invoice->reminder_status,
                ]),
            'invoice_share_available' => $proposal->accepted_at && !$proposal->archived_at
                && !$proposal->withdrawn_at && $canReconcile,
            'invoice_draft_available' => $summary['checkout_available'] && $summary['remaining'] > 0
                && filled($snapshot['sender_details'] ?? null),
            'reconciliation' => $reconciliation + ['history' => DB::table('proposal_payment_plans')
                ->where('proposal_id', $proposal->id)->latest('id')->limit(10)->get(['created_at', 'allocations'])
                ->map(fn ($plan) => ['created_at' => $plan->created_at, 'total' => array_sum(json_decode($plan->allocations, true, flags: JSON_THROW_ON_ERROR))])],
            'provider_enabled' => \App\Support\ProposalPaymentGateway::enabled(),
            'provider_payments' => DB::table('proposal_provider_payments')->where('proposal_id', $proposal->id)
                ->whereNotNull('external_id')->latest('created_at')->get(['id', 'payment_index', 'amount', 'status', 'confirmation_url', 'refunded_amount', 'review_reason']),
            'summary' => $summary['checkout_available'] ? ProposalPaymentHistory::withPaymentLinks($proposal, $summary) : $summary,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function createProviderPayment(Request $request, string $token, int $payment, \App\Support\ProposalPaymentGateway $gateway)
    {
        abort_unless($gateway::enabled(), 503);
        $data = $request->validate(['request_id' => 'required|uuid', 'remaining' => 'required|integer|min:1']);
        $row = ProposalAccess::owned($request, $token);
        $snapshot = ProposalAccess::snapshot($row);
        abort_unless($row->accepted_at && !$row->archived_at, 422);
        ProposalAccess::ensureCurrent($row, $snapshot);
        $summary = ProposalPaymentHistory::currentSummary($row, $snapshot, false);
        abort_unless(($summary['schedule'][$payment]['remaining'] ?? null) === (int) $data['remaining'], 409, 'Остаток изменился.');

        DB::table('proposal_provider_payments')->insertOrIgnore([
            'id' => $data['request_id'], 'proposal_id' => $row->id, 'payment_index' => $payment,
            'amount' => $data['remaining'], 'status' => 'creating', 'created_at' => now(),
        ]);
        $attempt = DB::table('proposal_provider_payments')->find($data['request_id']);
        abort_unless((int) $attempt->proposal_id === (int) $row->id && (int) $attempt->payment_index === $payment
            && (int) $attempt->amount === (int) $data['remaining'], 409);
        if (!$attempt->external_id) {
            $remote = $gateway->create($attempt, $row);
            $url = $remote['confirmation']['confirmation_url'] ?? '';
            abort_unless($gateway::matches($attempt, $remote) && \Illuminate\Support\Str::isUuid($remote['id'] ?? '')
                && strlen($url) <= 2048 && filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https',
                502, 'Провайдер вернул неожиданные данные.');
            DB::table('proposal_provider_payments')->where('id', $attempt->id)->whereNull('external_id')->update([
                'external_id' => $remote['id'], 'confirmation_url' => $url, 'status' => 'pending',
            ]);
        }

        return $this->receipts($request, $token);
    }

    public function syncProviderPayment(Request $request, string $token, string $attemptId)
    {
        $row = ProposalAccess::owned($request, $token);
        $attempt = DB::table('proposal_provider_payments')->where('proposal_id', $row->id)->whereNotNull('external_id')->find($attemptId);
        abort_unless($attempt, 404);
        app(\App\Support\ProposalPaymentSync::class)->sync($attempt, checkRefunds: true);

        return $this->receipts($request, $token);
    }

    public function providerPaymentStatus(string $token, string $attemptId)
    {
        $row = ProposalAccess::find($token);
        $attempt = DB::table('proposal_provider_payments')->where('proposal_id', $row->id)
            ->find($attemptId, ['status', 'amount', 'refunded_amount']);
        abort_unless($attempt, 404);

        $status = $attempt->status;
        if ($status === 'recorded' && $attempt->refunded_amount > 0) {
            $status = (int) $attempt->refunded_amount === (int) $attempt->amount ? 'refunded' : 'partially_refunded';
        }

        return response()->json(['status' => $status])->header('Cache-Control', 'private, no-store');
    }

    public function reconcilePayments(Request $request, string $token)
    {
        $data = $request->validate([
            'request_id' => 'required|uuid',
            'allocations' => 'present|array|list|max:12',
            'allocations.*' => 'required|integer|min:0|max:40000000000000',
        ]);
        DB::transaction(function () use ($request, $token, $data) {
            $row = ProposalAccess::owned($request, $token, true);
            $snapshot = ProposalAccess::snapshot($row);
            abort_unless($row->accepted_at && !$row->archived_at, 422);
            ProposalAccess::ensureCurrent($row, $snapshot);
            $allocations = array_map('intval', $data['allocations']);
            $existing = DB::table('proposal_payment_plans')->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless((int) $existing->proposal_id === (int) $row->id
                    && json_decode($existing->allocations, true, flags: JSON_THROW_ON_ERROR) === $allocations, 409);

                return;
            }

            $sources = ProposalPaymentHistory::sources($row, $snapshot);
            $paid = DB::table('proposal_receipts')->where('proposal_id', $row->id)->whereNull('voided_at')
                ->selectRaw('payment_index, SUM(amount) AS paid')->groupBy('payment_index')->pluck('paid', 'payment_index')->all();
            $schedule = ProposalPaymentHistory::paymentSummary($snapshot, $paid)['schedule'];
            if ($allocations !== []) {
                abort_unless(count($allocations) === count($schedule) && $sources
                    && array_sum($allocations) <= array_sum($sources), 422, 'Распределение превышает сумму прежних поступлений.');
                foreach ($allocations as $index => $amount) {
                    abort_if($amount > $schedule[$index]['remaining'], 422, 'Сумма превышает остаток платежа.');
                }
            }

            DB::table('proposal_payment_plans')->insert([
                'proposal_id' => $row->id, 'user_id' => $request->user()->id,
                'request_id' => $data['request_id'], 'sources' => json_encode($sources, JSON_THROW_ON_ERROR),
                'allocations' => json_encode($allocations, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            DB::table('proposal_payment_links')->where('proposal_id', $row->id)->delete();
        }, 3);

        return $this->receipts($request, $token);
    }

    public function storeReceipt(Request $request, string $token)
    {
        $data = $request->validate([
            'payment_index' => 'required|integer|between:0,11',
            'paid_on' => 'required|date_format:Y-m-d|before_or_equal:'.today('Europe/Moscow')->toDateString(),
            'reference' => 'nullable|string|max:120',
            'amount' => 'required|integer|min:1|max:40000000000000',
            'request_id' => 'required|uuid',
        ]);
        DB::transaction(function () use ($request, $token, $data) {
            $row = ProposalAccess::owned($request, $token, true);
            $this->recordReceipt($row, $data);
        }, 3);

        return $this->receipts($request, $token);
    }

    private function recordReceipt(object $row, array $data): void
    {
        $recorded = DB::table('proposal_receipts')->where('request_id', $data['request_id'])->first();
        if ($recorded) {
            $samePayment = (int) $recorded->proposal_id === (int) $row->id
                && (int) $recorded->payment_index === (int) $data['payment_index']
                && (int) $recorded->amount === (int) $data['amount']
                && $recorded->paid_on === $data['paid_on']
                && $recorded->reference === ($data['reference'] ?? null)
                && (!isset($data['invoice_id']) || !$recorded->invoice_id || (int) $recorded->invoice_id === (int) $data['invoice_id']);
            if (!$samePayment) {
                throw ValidationException::withMessages(['amount' => 'Этот идентификатор уже использован для другого платежа.']);
            }

            return;
        }
        $index = (int) $data['payment_index'];
        $snapshot = ProposalAccess::snapshot($row);
        if (isset($snapshot['base_option'])) {
            throw ValidationException::withMessages(['amount' => 'Сначала заказчик должен выбрать вариант сметы.']);
        }
        $schedule = ProposalPaymentHistory::paymentSummary($snapshot, []);
        $payment = $schedule['schedule'][$index] ?? null;
        $paid = DB::table('proposal_receipts')->where('proposal_id', $row->id)->whereNull('voided_at')
            ->selectRaw('payment_index, SUM(amount) AS paid')->groupBy('payment_index')->pluck('paid', 'payment_index')->all();
        $history = ProposalPaymentHistory::reconciliation($row, $snapshot);
        $remaining = $snapshot['total'] - array_sum($paid) - $history['previous'];
        if ($data['amount'] > $remaining) {
            throw ValidationException::withMessages(['amount' => 'Сумма превышает остаток по смете с учётом прежних поступлений.']);
        }
        $allocation = $history['allocations'][$index] ?? 0;
        if (!$payment || $data['amount'] > $payment['amount'] - ($paid[$index] ?? 0) - $allocation) {
            throw ValidationException::withMessages(['amount' => 'Сумма превышает остаток выбранного платежа.']);
        }
        DB::table('proposal_receipts')->insert($data + ['proposal_id' => $row->id, 'created_at' => now()]);
        DB::table('proposal_payment_links')->where('proposal_id', $row->id)->where('payment_index', $index)->delete();
    }

    public function inspectBankReceipts(Request $request, string $token)
    {
        $data = $request->validate(['file' => 'required|file|max:256']);
        $row = ProposalAccess::owned($request, $token);
        ProposalAccess::ensureCurrent($row, ProposalAccess::snapshot($row));
        abort_unless($row->accepted_at && !$row->archived_at, 422);
        $contents = $data['file']->get();
        $rows = $this->bankRows($row, $contents);

        return response()->json(['checksum' => hash('sha256', $contents), 'rows' => array_values(array_map(
            fn (array $line) => array_diff_key($line, ['request_id' => true]), $rows,
        ))])->header('Cache-Control', 'private, no-store');
    }

    public function applyBankReceipts(Request $request, string $token)
    {
        $data = $request->validate(['file' => 'required|file|max:256', 'selection' => 'required|json|max:6000', 'checksum' => 'required|regex:/^[a-f0-9]{64}$/D']);
        $selection = validator(['rows' => json_decode($data['selection'], true, flags: JSON_THROW_ON_ERROR)], [
            'rows' => 'required|array|list|min:1|max:100', 'rows.*' => 'required|array:line,payment_index',
            'rows.*.line' => 'required|integer|min:2|distinct', 'rows.*.payment_index' => 'required|integer|between:0,11',
        ])->validate()['rows'];

        DB::transaction(function () use ($request, $token, $data, $selection) {
            DB::table('users')->lockForUpdate()->find($request->user()->id);
            $row = ProposalAccess::owned($request, $token, true);
            $snapshot = ProposalAccess::snapshot($row);
            ProposalAccess::ensureCurrent($row, $snapshot);
            abort_unless($row->accepted_at && !$row->archived_at, 422);
            abort_if(ProposalPaymentHistory::reconciliation($row, $snapshot)['pending'],
                422, 'Сначала распределите прежние поступления.');
            $contents = $data['file']->get();
            abort_unless(hash_equals(hash('sha256', $contents), $data['checksum']), 409, 'Файл изменился. Повторите предпросмотр.');
            $rows = $this->bankRows($row, $contents);
            foreach ($selection as $selected) {
                $entry = $rows[$selected['line']] ?? null;
                if (!$entry || !in_array($entry['status'], ['ready', 'duplicate'], true)) {
                    throw ValidationException::withMessages(['selection' => 'Строка '.$selected['line'].' недоступна для импорта.']);
                }
                if ($entry['status'] === 'duplicate' && !DB::table('proposal_receipts')->where('request_id', $entry['request_id'])->exists()) {
                    throw ValidationException::withMessages(['selection' => 'Выбрана повторяющаяся строка '.$selected['line'].'.']);
                }
                $this->recordReceipt($row, [
                    'payment_index' => $selected['payment_index'], 'amount' => $entry['amount'],
                    'paid_on' => $entry['date'], 'reference' => 'Банк: '.$entry['id'], 'request_id' => $entry['request_id'],
                ]);
            }
        }, 3);

        return $this->receipts($request, $token);
    }

    public function inspectBankBatch(Request $request)
    {
        $data = $request->validate(['file' => 'required|file|max:256']);
        $contents = $data['file']->get();
        $owner = ProposalAccess::owner($request);
        $rows = \App\Support\BankReceiptCsv::read($contents, $owner, null);
        $targets = $this->bankTargets($rows, $owner);
        $payments = [];
        foreach ($rows as &$entry) {
            if ($entry['status'] !== 'ready') {
                continue;
            }

            $target = $targets[$entry['invoice']] ?? null;
            if (!$target) {
                $entry['status'] = $entry['invoice'] === '' ? 'missing_invoice' : 'other_invoice';
                continue;
            }

            $proposal = $target['proposal'];
            $entry['proposal'] = ['number' => $proposal->id, 'title' => $target['snapshot']['title']];
            $summary = $payments[$proposal->id] ??= ProposalPaymentHistory::currentSummary($proposal, $target['snapshot'], false);
            $entry['schedule'] = array_values(array_filter(array_map(
                fn ($payment, $index) => ['index' => $index, 'label' => $payment['label'], 'remaining' => $payment['remaining']],
                $summary['schedule'], array_keys($summary['schedule']),
            ), fn ($payment) => $payment['remaining'] >= $entry['amount']));
            if (!$entry['schedule']) {
                $entry['status'] = 'needs_review';
            }
        }
        unset($entry);

        return response()->json(['checksum' => hash('sha256', $contents), 'rows' => array_values(array_map(
            fn (array $entry) => array_diff_key($entry, ['request_id' => true]), $rows,
        ))])->header('Cache-Control', 'private, no-store');
    }

    public function applyBankBatch(Request $request)
    {
        $data = $request->validate(['file' => 'required|file|max:256', 'selection' => 'required|json|max:6000',
            'checksum' => 'required|regex:/^[a-f0-9]{64}$/D']);
        $selection = validator(['rows' => json_decode($data['selection'], true, flags: JSON_THROW_ON_ERROR)], [
            'rows' => 'required|array|list|min:1|max:100', 'rows.*' => 'required|array:line,payment_index',
            'rows.*.line' => 'required|integer|min:2|distinct', 'rows.*.payment_index' => 'required|integer|between:0,11',
        ])->validate()['rows'];
        $contents = $data['file']->get();
        abort_unless(hash_equals(hash('sha256', $contents), $data['checksum']), 409, 'Файл изменился. Повторите предпросмотр.');

        $recorded = DB::transaction(function () use ($request, $contents, $selection) {
            DB::table('users')->lockForUpdate()->find($request->user()->id);
            $owner = ProposalAccess::owner($request);
            $rows = \App\Support\BankReceiptCsv::read($contents, $owner, null);
            $selected = array_intersect_key($rows, array_flip(array_column($selection, 'line')));
            $targets = $this->bankTargets($selected, $owner, true);
            $count = 0;
            foreach ($selection as $item) {
                $entry = $rows[$item['line']] ?? null;
                if (!$entry || !in_array($entry['status'], ['ready', 'duplicate'], true)) {
                    throw ValidationException::withMessages(['selection' => 'Строка '.$item['line'].' недоступна для импорта.']);
                }
                $target = $targets[$entry['invoice']] ?? null;
                if (!$target) {
                    throw ValidationException::withMessages(['selection' => 'Для строки '.$item['line'].' нужен актуальный счёт.']);
                }
                $proposal = $target['proposal'];
                abort_if(ProposalPaymentHistory::reconciliation($proposal, $target['snapshot'])['pending'],
                    422, 'Сначала распределите прежние поступления в КП № '.$proposal->id.'.');
                $exists = DB::table('proposal_receipts')->where('request_id', $entry['request_id'])->exists();
                if ($entry['status'] === 'duplicate' && !$exists) {
                    throw ValidationException::withMessages(['selection' => 'Выбрана повторяющаяся строка '.$entry['line'].'.']);
                }
                $this->recordReceipt($proposal, [
                    'payment_index' => $item['payment_index'], 'amount' => $entry['amount'], 'paid_on' => $entry['date'],
                    'reference' => 'Банк: '.$entry['id'], 'request_id' => $entry['request_id'],
                    'invoice_id' => $target['invoice_id'],
                ]);
                $count += (int) !$exists;
            }

            return $count;
        }, 3);

        return response()->json(['recorded' => $recorded]);
    }

    private function bankTargets(array $rows, string $owner, bool $lock = false): array
    {
        $ids = [];
        foreach ($rows as $entry) {
            if (preg_match('/^INV-([0-9]{6,12})$/D', $entry['invoice'], $matches)
                && ProposalInvoiceController::number((int) $matches[1]) === $entry['invoice']) {
                $ids[] = (int) $matches[1];
            }
        }

        $invoices = DB::table('proposal_invoices')->whereIntegerInRaw('id', $ids)->whereNull('cancelled_at')->get(['id', 'proposal_id']);
        $query = DB::table('proposals')->where('owner', $owner)->whereIntegerInRaw('id', $invoices->pluck('proposal_id'))
            ->whereNotNull('accepted_at')->whereNull('archived_at')->whereNull('withdrawn_at')->orderBy('id');
        $proposals = ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('id');
        if ($lock) {
            $invoices = DB::table('proposal_invoices')->whereIntegerInRaw('id', $ids)->whereNull('cancelled_at')->get(['id', 'proposal_id']);
        }
        $targets = [];
        foreach ($invoices as $invoice) {
            $proposal = $proposals->get($invoice->proposal_id);
            if ($proposal) {
                $snapshot = ProposalAccess::snapshot($proposal);
                if (!ProposalAccess::replacement($proposal, $snapshot)) {
                    $targets[ProposalInvoiceController::number($invoice->id)] = ['proposal' => $proposal, 'snapshot' => $snapshot, 'invoice_id' => $invoice->id];
                }
            }
        }

        return $targets;
    }

    private function bankRows(object $row, string $contents): array
    {
        $invoices = DB::table('proposal_invoices')->where('proposal_id', $row->id)->whereNull('cancelled_at')
            ->pluck('id')->map(fn ($id) => ProposalInvoiceController::number($id))->all();

        return \App\Support\BankReceiptCsv::read($contents, $row->owner, $invoices);
    }

    public function voidReceipt(Request $request, string $token, int $receipt)
    {
        DB::transaction(function () use ($request, $token, $receipt) {
            $row = ProposalAccess::owned($request, $token, true);
            $query = DB::table('proposal_receipts')->where('proposal_id', $row->id)->where('id', $receipt);
            $entry = $query->first(['payment_index', 'voided_at']);
            abort_unless($entry, 404);
            if (!$entry->voided_at) {
                $query->update(['voided_at' => now()]);
                DB::table('proposal_payment_links')->where('proposal_id', $row->id)
                    ->where('payment_index', $entry->payment_index)->delete();
            }
        }, 3);

        return $this->receipts($request, $token);
    }

    public function savePaymentLink(Request $request, string $token, int $payment)
    {
        $data = $request->validate(['url' => 'present|nullable|url:https|max:2048', 'remaining' => 'required|integer|min:1']);
        DB::transaction(function () use ($request, $token, $payment, $data) {
            $row = ProposalAccess::owned($request, $token, true);
            abort_unless($row->accepted_at && !$row->archived_at, 422, 'Сначала согласуйте предложение.');
            ProposalAccess::ensureCurrent($row, ProposalAccess::snapshot($row));
            $summary = ProposalPaymentHistory::currentSummary($row, ProposalAccess::snapshot($row), false);
            abort_if($summary['requires_reconciliation'], 422, 'В предыдущих версиях есть оплаты. Сверьте остаток вручную.');
            $current = $summary['schedule'][$payment] ?? null;
            abort_unless($current && $current['remaining'] === (int) $data['remaining'], 409, 'Остаток изменился. Обновите оплаты.');
            $key = ['proposal_id' => $row->id, 'payment_index' => $payment];
            if (empty($data['url'])) {
                DB::table('proposal_payment_links')->where($key)->delete();
            } else {
                DB::table('proposal_payment_links')->upsert([$key + [
                    'url' => $data['url'], 'remaining' => $data['remaining'],
                ]], ['proposal_id', 'payment_index'], ['url', 'remaining']);
            }
        }, 3);

        return response()->noContent();
    }
}
