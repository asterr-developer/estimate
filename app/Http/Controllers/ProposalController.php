<?php

namespace App\Http\Controllers;

use Dompdf\Dompdf;
use Dompdf\Options;
use App\Support\Money;
use App\Support\ProjectTotals;
use App\Support\ProposalWorkbook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProposalController extends Controller
{
    public function catalog(): array
    {
        return [
            ['name' => 'Аудит и прототип', 'price' => 18000],
            ['name' => 'Дизайн интерфейса', 'price' => 25500],
            ['name' => 'Адаптивная вёрстка', 'price' => 16000],
            ['name' => 'Настройка аналитики', 'price' => 6500],
        ];
    }

    public function tasks(Request $request, \App\Support\ProposalTaskFeed $feed)
    {
        $counts = $request->boolean('counts');
        $data = $feed->build($this->owner($request), $request->user()?->id, $counts);

        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        $owner = $this->owner($request);
        $receipts = DB::table('proposal_receipts as r')->join('proposals as p', 'p.id', '=', 'r.proposal_id')
            ->where('p.owner', $owner)->whereNull('r.voided_at')->select('r.proposal_id', 'r.payment_index')
            ->selectRaw('sum(r.amount) as paid')->groupBy('r.proposal_id', 'r.payment_index')->get()->groupBy('proposal_id');
        $rows = DB::table('proposals')->where('owner', $owner)->orderByDesc('id')->get();
        $costs = $this->costsFor($rows->pluck('id'));
        $ids = $rows->pluck('id');
        $emailStatuses = DB::table('proposal_email_attempts')->whereIn('id', DB::table('proposal_email_attempts')
            ->whereIn('proposal_id', $ids)->selectRaw('MAX(id)')->groupBy('proposal_id'))->pluck('status', 'proposal_id');
        $contactStates = DB::table('proposal_contact_tasks')->whereIn('proposal_id', $ids)->get()->keyBy('proposal_id');
        $acceptedRevisions = \App\Support\ProposalReplacement::acceptedClientsByParent($owner, $ids->all());
        $reconciliations = \App\Support\ProposalPaymentHistory::batchReconciliations($owner, $rows);
        $rows = $rows->map(function ($row) use ($receipts, $costs, $emailStatuses, $contactStates, $acceptedRevisions, $reconciliations) {
            $data = $this->serialize($row);
            $paid = $receipts->get($row->id, collect())->pluck('paid', 'payment_index')->all();
            $summary = \App\Support\ProposalPaymentHistory::reconciledSummary($row, $data['snapshot'], $paid, $reconciliations[$row->id]);

            return $data + ['archived_at' => $row->archived_at, 'payment_summary' => $summary,
                'payment_follow_up' => $data['status'] === 'accepted'
                    && !in_array($data['snapshot']['client'], $acceptedRevisions[$row->id] ?? [], true),
                'email_status' => $emailStatuses->get($row->id), 'contact_task' => $contactStates->get($row->id),
                'margin' => $this->margin($costs->get($row->id, collect()), $data['snapshot'])];
        });

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function updateContactTask(Request $request, string $token)
    {
        $data = $request->validate(['state' => 'required|in:open,snoozed,done']);
        $row = $this->owned($request, $token);
        $item = $this->serialize($row);
        $this->ensureCurrent($row, $item);
        abort_unless(!$row->archived_at && $item['status'] === 'pending', 422);
        if ($data['state'] === 'open') {
            DB::table('proposal_contact_tasks')->where('proposal_id', $row->id)->delete();

            return response()->json(['contact_task' => null]);
        }

        $task = ['state' => $data['state'], 'until' => $data['state'] === 'snoozed' ? now()->addDay()->toDateTimeString() : null];
        DB::table('proposal_contact_tasks')->updateOrInsert(['proposal_id' => $row->id], $task);

        return response()->json(['contact_task' => $task]);
    }

    public function listing(Request $request)
    {
        $data = $request->validate([
            'q' => 'nullable|string|max:150', 'archived' => 'nullable|boolean',
            'status' => 'nullable|in:all,pending,changes,accepted,expired,withdrawn',
            'page' => 'nullable|integer|min:1|max:1000000',
        ]);
        $base = DB::table('proposals')->where('owner', $this->owner($request));
        $base = !empty($data['archived']) ? $base->whereNotNull('archived_at') : $base->whereNull('archived_at');
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $json = fn ($key) => $sqlite ? "json_extract(snapshot, '$.$key')" : "json_unquote(json_extract(snapshot, '$.$key'))";
        $validUntil = $json('valid_until');
        $today = today('Europe/Moscow')->toDateString();
        $status = "CASE WHEN accepted_at IS NOT NULL THEN 'accepted'
            WHEN withdrawn_at IS NOT NULL THEN 'withdrawn'
            WHEN $validUntil IS NOT NULL AND $validUntil <> 'null' AND $validUntil < ? THEN 'expired'
            WHEN revision_requested_at IS NOT NULL THEN 'changes' ELSE 'pending' END";
        $filter = $data['status'] ?? 'all';
        if ($filter !== 'all') {
            $base->whereRaw("($status) = ?", [$today, $filter]);
        }

        $search = mb_strtolower(trim($data['q'] ?? ''));
        if ($search !== '') {
            if ($sqlite) {
                DB::connection()->getPdo()->sqliteCreateFunction('proposal_lower', fn ($value) => mb_strtolower($value ?? ''), 1);
            }
            $lower = $sqlite ? 'proposal_lower' : 'LOWER';
            $number = $sqlite ? "printf('кп-%04d', id)" : "concat('кп-', lpad(id, greatest(4, length(id)), '0'))";
            $contains = $sqlite ? 'instr' : 'locate';
            $base->where(function ($query) use ($search, $json, $lower, $number, $contains, $sqlite) {
                foreach (["$lower(".$json('title').')', "$lower(".$json('client').')', $number] as $field) {
                    $args = $sqlite ? "$field, ?" : "?, $field";
                    $query->orWhereRaw("$contains($args) > 0", [$search]);
                }
            });
        }

        $page = $base->addSelect(['email_status' => DB::table('proposal_email_attempts')
            ->select('status')->whereColumn('proposal_id', 'proposals.id')->latest('id')->limit(1)])
            ->orderByDesc('id')->simplePaginate(25);
        $paid = DB::table('proposal_receipts')->whereIn('proposal_id', $page->getCollection()->pluck('id'))
            ->whereNull('voided_at')->select('proposal_id', 'payment_index')
            ->selectRaw('sum(amount) as paid')->groupBy('proposal_id', 'payment_index')->get()->groupBy('proposal_id');

        $costs = $this->costsFor($page->getCollection()->pluck('id'));
        $acceptedRevisions = \App\Support\ProposalReplacement::acceptedClientsByParent(
            $this->owner($request), $page->getCollection()->pluck('id')->all(),
        );
        $reconciliations = \App\Support\ProposalPaymentHistory::batchReconciliations($this->owner($request), $page->getCollection());
        $items = $page->getCollection()->map(function ($row) use ($paid, $costs, $acceptedRevisions, $reconciliations) {
            $item = $this->serialize($row);
            $summary = \App\Support\ProposalPaymentHistory::reconciledSummary($row, $item['snapshot'], $paid->get($row->id, collect())->pluck('paid', 'payment_index')->all(), $reconciliations[$row->id]);

            return array_intersect_key($item, array_flip(['id', 'token', 'status', 'revision_of', 'revision_requested_at', 'first_viewed_at'])) + [
                'archived_at' => $row->archived_at,
                'email_status' => $row->email_status,
                'next_action' => match (true) {
                    $row->archived_at !== null || in_array($item['snapshot']['client'], $acceptedRevisions[$row->id] ?? [], true) => null,
                    $item['status'] === 'changes' => 'review_changes',
                    $item['status'] === 'accepted' && collect($summary['schedule'])->contains('overdue', true) => 'check_payment',
                    $item['status'] === 'accepted' => 'additional_work',
                    default => null,
                },
                'snapshot' => array_intersect_key($item['snapshot'], array_flip(['title', 'client', 'total', 'variant'])),
                'payment_summary' => ['paid' => $summary['paid'], 'remaining' => $summary['remaining']],
                'margin' => $this->margin($costs->get($row->id, collect()), $item['snapshot']),
            ];
        });

        return response()->json(['items' => $items, 'has_next' => $page->hasMorePages()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function listingDetails(Request $request, string $token)
    {
        $row = $this->owned($request, $token);
        $related = DB::table('proposals')->where('owner', $row->owner);
        $previous = $row->revision_of ? (clone $related)->find($row->revision_of) : null;
        $children = $related->where('revision_of', $row->id)->get(['id', 'share_token as token', 'created_at']);

        return response()->json([
            'item' => $this->serialize($row),
            'internal_costs' => DB::table('proposal_costs')->where('proposal_id', $row->id)->get()
                ->mapWithKeys(fn ($cost) => [$cost->line_index => intdiv($cost->unit_cost_cents, 100).'.'.str_pad((string) ($cost->unit_cost_cents % 100), 2, '0', STR_PAD_LEFT)]),
            'previous' => $previous ? $this->serialize($previous) : null,
            'children' => $children,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function projectCard(Request $request, string $token)
    {
        $current = $this->owned($request, $token);
        $related = DB::table('proposals')->where('owner', $current->owner);
        if ($current->crm_deal_key) {
            $related->where('crm_deal_key', $current->crm_deal_key);
        } else {
            $seen = collect([$current->id]);
            $root = $current;
            while ($root->revision_of && !$seen->contains($root->revision_of)) {
                $root = DB::table('proposals')->where('owner', $current->owner)->find($root->revision_of);
                if (!$root) break;
                $seen->push($root->id);
            }
            do {
                $children = DB::table('proposals')->where('owner', $current->owner)
                    ->whereIn('revision_of', $seen)->pluck('id')->diff($seen);
                $seen = $seen->merge($children)->unique()->values();
            } while ($children->isNotEmpty());
            $related->where(function ($query) use ($seen) {
                $query->whereIn('id', $seen)->orWhereIn('revision_of', $seen);
            });
        }
        $versions = $related->orderBy('id')->get();
        $ids = $versions->pluck('id');
        $userId = $request->user()?->id ?? 0;
        $drafts = DB::table('workspace_records')->where('user_id', $userId)->where('kind', 'drafts')
            ->when($current->crm_deal_key, fn ($query) => $query->where('crm_deal_key', $current->crm_deal_key),
                fn ($query) => $query->whereIn('id', $versions->pluck('source_draft_id')->filter()->unique()))->get(['id']);
        $threads = DB::table('mini_requests')->where('user_id', $userId)->where(function ($query) use ($ids, $drafts, $versions) {
            $query->whereIn('proposal_id', $ids)
                ->orWhereIn('id', $versions->pluck('source_mini_request_id')->filter()->unique());
            if ($drafts->isNotEmpty()) $query->orWhereIn('draft_id', $drafts->pluck('id'));
        })->orderBy('created_at')->get();
        $messages = DB::table('mini_messages')->whereIn('mini_request_id', $threads->pluck('id'))
            ->orderBy('id')->get()->groupBy('mini_request_id');
        $receipts = DB::table('proposal_receipts')->whereIntegerInRaw('proposal_id', $ids)->whereNull('voided_at')
            ->orderBy('paid_on')->orderBy('id')->get(['id', 'proposal_id', 'payment_index', 'amount', 'paid_on', 'reference'])->groupBy('proposal_id');
        $costs = $this->costsFor($ids);
        $items = $versions->map(function ($row) use ($receipts, $costs) {
            $item = $this->serialize($row, includeAgreement: true);
            $entries = $receipts->get($row->id, collect());
            $item['receipts'] = $entries->values();
            $item['payment_summary'] = \App\Support\ProposalPaymentHistory::paymentSummary($item['snapshot'],
                $entries->groupBy('payment_index')->map(fn ($rows) => $rows->sum('amount'))->all());
            $item['margin'] = $this->margin($costs->get($row->id, collect()), $item['snapshot']);
            $item['documents'] = ['pdf' => '/api/proposals/'.$row->share_token.'/pdf',
                'xlsx' => '/api/proposals/'.$row->share_token.'/xlsx'];
            return $item;
        });
        $threads = $threads->map(fn ($row) => [
            'id' => $row->id, 'customer' => $row->customer, 'subject' => $row->subject,
            'created_at' => $row->created_at, 'messages' => $messages->get($row->id, collect())->values(),
        ]);
        $latest = $items->last();

        return response()->json([
            'project' => ['deal_key' => $current->crm_deal_key, 'client' => $this->serialize($current)['snapshot']['client']],
            'summary' => ProjectTotals::summarize($items),
            'versions' => $items, 'stages' => $latest['snapshot']['stages'] ?? [], 'threads' => $threads,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        [$data, $owner, $revisionOf, $clientRecordId, $costs] = $this->validatedProposal($request);
        $draftId = $request->validate(['draft_id' => 'nullable|integer|min:1'])['draft_id'] ?? null;
        $draft = $draftId === null ? null : DB::table('workspace_records')->where('kind', 'drafts')
            ->where('user_id', $request->user()?->id ?? 0)->find($draftId);
        abort_if($draftId !== null && !$draft, 404);
        $previousKey = $revisionOf === null ? null : DB::table('proposals')->where('owner', $owner)
            ->where('id', $revisionOf)->value('crm_deal_key');
        abort_if($previousKey !== null && $draft?->crm_deal_key !== null && $previousKey !== $draft->crm_deal_key, 422);

        $id = DB::transaction(function () use ($owner, $previousKey, $draft, $revisionOf, $clientRecordId, $data, $costs) {
            if ($revisionOf !== null && $data['change_type'] === 'revision') {
                abort_unless(DB::table('proposals')->where('owner', $owner)->lockForUpdate()->find($revisionOf), 404);
            }
            $thread = $draft ? DB::table('mini_requests')->where('user_id', $draft->user_id)
                ->where('draft_id', $draft->id)->orderBy('id')->value('id') : null;
            $id = DB::table('proposals')->insertGetId([
                'owner' => $owner,
                'crm_deal_key' => $previousKey ?? $draft?->crm_deal_key,
                'revision_of' => $revisionOf,
                'source_draft_id' => $draft?->id,
                'source_mini_request_id' => $thread,
                'client_record_id' => $clientRecordId,
                'share_token' => bin2hex(random_bytes(32)),
                'snapshot' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
            foreach ($costs as $index => $cost) {
                DB::table('proposal_costs')->insert(['proposal_id' => $id, 'line_index' => $index, 'unit_cost_cents' => $cost]);
            }
            return $id;
        }, 3);

        return response()->json($this->serialize(DB::table('proposals')->find($id)), 201);
    }

    public function review(Request $request)
    {
        [$data] = $this->validatedProposal($request);
        $warnings = [];
        foreach (['sender_details' => 'подрядчика', 'client_details' => 'заказчика'] as $key => $party) {
            if (empty($data[$key])) {
                $warnings[] = 'Не заполнены реквизиты '.$party.'.';
            }
        }

        return response()->json(['snapshot' => $data, 'warnings' => $warnings])->header('Cache-Control', 'private, no-store');
    }

    private function validatedProposal(Request $request): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:120',
            'sender' => 'required|string|max:100',
            'client' => 'required|string|max:100',
            'sender_details' => 'nullable|string|max:240',
            'sender_contact' => 'nullable|string|max:180',
            'client_details' => 'nullable|string|max:240',
            'starts_on' => 'nullable|required_with:ends_on|date_format:Y-m-d',
            'ends_on' => 'nullable|required_with:starts_on|date_format:Y-m-d|after_or_equal:starts_on',
            'notes' => 'nullable|string|max:1500',
            'basis' => 'nullable|string|max:180',
            'price_type' => 'nullable|in:fixed,approximate',
            'change_type' => 'nullable|in:original,revision,additional_work',
            'valid_until' => 'nullable|date_format:Y-m-d|after_or_equal:'.today('Europe/Moscow')->toDateString(),
            'discount' => 'required|integer|between:0,100',
            'revision_of' => 'nullable|integer|min:1',
            'client_record_id' => 'nullable|integer|min:1',
            'advance_percent' => 'nullable|integer|between:0,100',
            'vat_mode' => 'nullable|in:none,added,included',
            'vat_rate' => 'nullable|required_if:vat_mode,added,included|integer|in:0,5,7,10,20,22',
            'payments' => 'nullable|array|list|max:12',
            'payments.*' => 'required|array:label,percent,due_on',
            'payments.*.due_on' => 'nullable|date_format:Y-m-d',
            'payments.*.label' => 'required|string|max:120',
            'payments.*.percent' => 'required|integer|between:1,100',
            'stages' => 'nullable|array|list|max:10',
            'stages.*' => 'required|array:key,name,due_on',
            'stages.*.key' => 'required|alpha_dash:ascii|max:40|distinct',
            'stages.*.name' => 'required|string|max:100',
            'stages.*.due_on' => 'nullable|date_format:Y-m-d',
            'lines' => 'required|array|list|min:1|max:30',
            'lines.*' => 'required|array:name,quantity,price,unit,stage,cost,optional',
            'lines.*.name' => 'required|string|max:120',
            'lines.*.stage' => 'nullable|alpha_dash:ascii|max:40',
            'lines.*.unit' => 'nullable|string|max:16',
            'lines.*.quantity' => 'required|integer|between:1,999',
            'lines.*.price' => ['required', Money::priceRule()],
            'lines.*.cost' => ['nullable', Money::priceRule()],
            'lines.*.optional' => 'sometimes|boolean',
        ]);
        $owner = $this->owner($request);
        $revisionOf = $data['revision_of'] ?? null;
        $clientRecordId = $data['client_record_id'] ?? null;
        unset($data['revision_of'], $data['client_record_id']);
        if ($clientRecordId !== null && (!$request->user() || !DB::table('workspace_records')
            ->where('user_id', $request->user()->id)->where('kind', 'clients')->where('id', $clientRecordId)->exists())) {
            throw ValidationException::withMessages(['client_record_id' => 'Выберите заказчика из вашего справочника.']);
        }
        $previous = $revisionOf === null ? null : DB::table('proposals')->where('owner', $owner)->find($revisionOf);
        if ($revisionOf !== null && !$previous) {
            throw ValidationException::withMessages(['revision_of' => 'Исходная смета отсутствует в вашей истории.']);
        }
        if (($data['change_type'] ?? null) === 'additional_work' && (!$previous?->accepted_at || $previous->withdrawn_at)) {
            throw ValidationException::withMessages(['revision_of' => 'Допработы можно оформить только к согласованной смете.']);
        }
        $data['price_type'] ??= 'fixed';
        $data['change_type'] = $revisionOf === null ? 'original' : (($data['change_type'] ?? null) === 'additional_work' ? 'additional_work' : 'revision');
        if (!$request->user() && collect($data['lines'])->contains(fn ($line) => isset($line['cost']))) {
            throw ValidationException::withMessages(['lines' => 'Войдите в кабинет, чтобы сохранять себестоимость.']);
        }
        $data['stages'] ??= [];
        $stageTotals = [];
        foreach ($data['stages'] as $index => $stage) {
            $due = $stage['due_on'] ?? null;
            if ($due !== null && ((!empty($data['starts_on']) && $due < $data['starts_on'])
                || (!empty($data['ends_on']) && $due > $data['ends_on']))) {
                throw ValidationException::withMessages(["stages.$index.due_on" => 'Срок этапа должен быть в пределах срока работ.']);
            }
            $stageTotals[$stage['key']] = 0;
        }

        $costs = [];
        foreach ($data['lines'] as $index => &$line) {
            if (isset($line['cost']) && $line['cost'] !== '') $costs[$index] = Money::cents($line['cost']);
            unset($line['cost']);
            $line['quantity'] = (int) $line['quantity'];
            $line['price_cents'] = Money::cents($line['price']);
            $line['price'] = $line['price_cents'] % 100 === 0
                ? intdiv($line['price_cents'], 100)
                : number_format($line['price_cents'] / 100, 2, '.', '');
            $line['amount'] = $line['quantity'] * $line['price_cents'];
            $stage = $line['stage'] ?? null;
            if ($stage !== null) {
                if (!array_key_exists($stage, $stageTotals)) {
                    throw ValidationException::withMessages(["lines.$index.stage" => 'Выберите существующий этап.']);
                }
            }
        }
        unset($line);

        $data = $this->calculateTotals($data);
        $baseLines = array_filter($data['lines'], fn ($line) => empty($line['optional']));
        if (count($baseLines) !== count($data['lines'])) {
            if ($baseLines === []) {
                throw ValidationException::withMessages(['lines' => 'Добавьте хотя бы одну позицию в базовый вариант.']);
            }
            $data['variant'] = 'expanded';
            $base = $data;
            $base['variant'] = 'base';
            $base['lines'] = array_values($baseLines);
            $data['base_option'] = $this->calculateTotals($base);
        }

        return [$data, $owner, $revisionOf, $clientRecordId, $costs];
    }

    private function calculateTotals(array $data): array
    {
        $total = array_sum(array_column($data['lines'], 'amount'));
        $stageTotals = [];
        foreach ($data['lines'] as $line) {
            if (isset($line['stage'])) {
                $stageTotals[$line['stage']] = ($stageTotals[$line['stage']] ?? 0) + $line['amount'];
            }
        }
        foreach ($data['stages'] as &$stage) {
            $stage['subtotal'] = $stageTotals[$stage['key']] ?? 0;
        }
        unset($stage);

        $data['discount'] = (int) $data['discount'];
        $data['subtotal'] = $total;
        $data['discount_amount'] = Money::ratio($total, $data['discount']);
        $discounted = $total - $data['discount_amount'];
        $data['vat_mode'] ??= 'none';
        $data['vat_rate'] = $data['vat_mode'] === 'none' ? null : (int) $data['vat_rate'];
        $rate = $data['vat_rate'] ?? 0;
        $data['vat_amount'] = Money::ratio($discounted, $rate, $data['vat_mode'] === 'included' ? 100 + $rate : 100);
        $data['vat_base'] = $data['vat_mode'] === 'included' ? $discounted - $data['vat_amount'] : $discounted;
        $data['total'] = $data['vat_base'] + $data['vat_amount'];
        $data['advance_percent'] = (int) ($data['advance_percent'] ?? 0);
        $data['payments'] ??= [];
        if ($data['payments'] !== [] && array_sum(array_column($data['payments'], 'percent')) !== 100) {
            throw ValidationException::withMessages(['payments' => 'Доли платежей должны в сумме составлять 100%.']);
        }
        if ($data['payments'] !== [] && $data['advance_percent'] !== 0) {
            throw ValidationException::withMessages(['payments' => 'Укажите аванс первой строкой графика или используйте отдельное поле аванса.']);
        }
        $share = $paid = 0;
        foreach ($data['payments'] as &$payment) {
            $payment['percent'] = (int) $payment['percent'];
            $share += $payment['percent'];
            $cumulative = Money::ratio($data['total'], $share);
            $payment['amount'] = $cumulative - $paid;
            $paid = $cumulative;
        }
        unset($payment);
        $data['advance'] = Money::ratio($data['total'], $data['advance_percent']);
        $data['balance'] = $data['total'] - $data['advance'];

        return $data;
    }

    public function show(string $token)
    {
        $row = $this->find($token);
        $proposal = $this->serialize($row);
        if ($proposal['revision_of']) {
            $previous = DB::table('proposals')->where('owner', $row->owner)->find($proposal['revision_of']);
            if ($previous) {
                $snapshot = json_decode($previous->snapshot, true, flags: JSON_THROW_ON_ERROR);
                if (($snapshot['client'] ?? null) === ($proposal['snapshot']['client'] ?? null)) {
                    $proposal['comparison'] = [
                        'previous_id' => $previous->id,
                        'line_changes' => \App\Support\ProposalLineDiff::compare($snapshot['lines'] ?? [], $proposal['snapshot']['lines'] ?? []),
                        'total_delta' => $proposal['snapshot']['total'] - $snapshot['total'],
                        'schedule_changed' => ($proposal['snapshot']['payments'] ?? []) !== ($snapshot['payments'] ?? []),
                        'dates_changed' => ($proposal['snapshot']['starts_on'] ?? null) !== ($snapshot['starts_on'] ?? null)
                            || ($proposal['snapshot']['ends_on'] ?? null) !== ($snapshot['ends_on'] ?? null),
                    ];
                }
            }
        }

        if ($replacement = $this->replacement($row, $proposal)) {
            $proposal['replacement'] = $replacement;
        }
        if ($row->accepted_at) {
            $proposal['payments'] = $this->publicPayments($row, $proposal['snapshot'], !$row->archived_at && empty($proposal['replacement']));
        }
        unset($proposal['client_record_id'], $proposal['first_viewed_at']);

        return response()->json($proposal)->header('Cache-Control', 'private, no-store');
    }

    private function replacement(object $row, array $proposal): ?array
    {
        return \App\Support\ProposalReplacement::find($row, $proposal['snapshot']['client']);
    }

    private function ensureCurrent(object $row, array $proposal): void
    {
        if ($this->replacement($row, $proposal)) {
            throw ValidationException::withMessages(['proposal' => 'Выпущена новая версия. Откройте актуальное предложение.']);
        }
    }

    public function accept(Request $request, string $token)
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'variant' => 'nullable|in:base,expanded']);
        DB::transaction(function () use ($token, $data) {
            $row = DB::table('proposals')->where('share_token', $token)->lockForUpdate()->first();
            abort_unless($row, 404);
            $proposal = $this->serialize($row);
            if ($proposal['status'] === 'withdrawn' || ($proposal['accepted_at'] === null && $proposal['expired'])) {
                throw ValidationException::withMessages(['name' => 'Предложение отозвано или срок его действия истёк.']);
            }
            $snapshot = $proposal['snapshot'];
            $variant = $data['variant'] ?? null;
            if ($proposal['accepted_at'] !== null) {
                if ($variant !== null && $variant !== ($snapshot['variant'] ?? null)) {
                    throw ValidationException::withMessages(['variant' => 'Другой вариант уже согласован.']);
                }
                return;
            }
            $this->ensureCurrent($row, $proposal);
            if (isset($snapshot['base_option']) !== ($variant !== null)) {
                throw ValidationException::withMessages(['variant' => 'Проверьте выбранный вариант предложения.']);
            }

            $agreement = null;
            if ($variant !== null) {
                $expanded = $snapshot;
                unset($expanded['base_option']);
                $agreement = ['base' => $snapshot['base_option'], 'expanded' => $expanded];
            }
            $feedback = $proposal['line_feedback'];
            if ($variant === 'base') {
                $indexes = [];
                foreach ($snapshot['lines'] as $index => $line) {
                    if (empty($line['optional'])) $indexes[$index] = count($indexes);
                }
                $costs = DB::table('proposal_costs')->where('proposal_id', $row->id);
                $previousCosts = $costs->pluck('unit_cost_cents', 'line_index');
                $costs->delete();
                foreach ($indexes as $from => $to) {
                    if ($previousCosts->has($from)) {
                        DB::table('proposal_costs')->insert([
                            'proposal_id' => $row->id, 'line_index' => $to, 'unit_cost_cents' => $previousCosts[$from],
                        ]);
                    }
                }
                $feedback = array_values(array_filter($feedback, fn ($note) => isset($indexes[$note['index']])));
                foreach ($feedback as &$note) {
                    $note['index'] = $indexes[$note['index']];
                }
                unset($note);
                $snapshot = $snapshot['base_option'];
            }
            unset($snapshot['base_option']);
            if ($agreement !== null) {
                $snapshot['_offered_variants'] = $agreement;
            }
            foreach ($snapshot['lines'] as &$line) {
                unset($line['optional']);
            }
            unset($line);

            DB::table('proposals')->where('id', $row->id)->update([
                'accepted_by' => $data['name'], 'accepted_at' => now(),
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'line_feedback' => json_encode($feedback, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        }, 3);

        return $this->show($token);
    }

    public function withdraw(Request $request, string $token)
    {
        $query = DB::table('proposals')->where('owner', $this->owner($request))->where('share_token', $token);
        abort_unless((clone $query)->exists(), 404, 'Предложение не найдено.');
        (clone $query)->whereNull('accepted_at')->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);
        $proposal = $this->serialize($query->first());
        if ($proposal['status'] === 'accepted') {
            throw ValidationException::withMessages(['proposal' => 'Клиент уже ответил. Отозвать это предложение нельзя.']);
        }

        return response()->json($proposal)->header('Cache-Control', 'private, no-store');
    }

    public function requestChanges(Request $request, string $token)
    {
        $data = $request->validate([
            'comment' => 'nullable|required_without:positions|string|max:1500',
            'positions' => 'nullable|required_without:comment|array|list|max:30',
            'positions.*' => 'required|array:index,comment',
            'positions.*.index' => 'required|integer|min:0|distinct',
            'positions.*.comment' => 'required|string|max:500',
        ]);
        DB::transaction(function () use ($token, $data) {
            $row = DB::table('proposals')->where('share_token', $token)->lockForUpdate()->first();
            abort_unless($row, 404);
            $proposal = $this->serialize($row);
            $this->ensureCurrent($row, $proposal);
            foreach ($data['positions'] ?? [] as $position) {
                if (!isset($proposal['snapshot']['lines'][$position['index']])) {
                    throw ValidationException::withMessages(['positions' => 'Позиция отсутствует в этой версии сметы.']);
                }
            }
            if (!in_array($proposal['status'], ['pending', 'changes'], true)) {
                throw ValidationException::withMessages(['comment' => 'Запрос правок для этого предложения недоступен.']);
            }
            if ($row->revision_requested_at !== null) {
                $followups = $proposal['change_followups'];
                if (count($followups) >= 30) {
                    throw ValidationException::withMessages(['comment' => 'Достигнут предел уточнений для этой версии. Свяжитесь с подрядчиком.']);
                }
                $entry = ['comment' => $data['comment'] ?? null, 'positions' => $data['positions'] ?? []];
                $last = $followups ? end($followups) : ['comment' => $row->revision_comment, 'positions' => $proposal['line_feedback']];
                $lastPositions = array_map(fn ($note) => array_intersect_key($note, ['index' => true, 'comment' => true]), $last['positions']);
                if ($entry === ['comment' => $last['comment'], 'positions' => $lastPositions]) {
                    return;
                }
                $entry['positions'] = array_map(fn ($note) => $note + [
                    'name' => $proposal['snapshot']['lines'][$note['index']]['name'],
                ], $entry['positions']);
                $followups[] = $entry + ['created_at' => now()->toISOString()];
                DB::table('proposals')->where('id', $row->id)->update([
                    'change_followups' => json_encode($followups, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);

                return;
            }
            DB::table('proposals')->where('id', $row->id)->update([
                'revision_comment' => $data['comment'] ?? null, 'revision_requested_at' => now(),
                'line_feedback' => json_encode($data['positions'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        }, 3);

        return $this->show($token);
    }

    public function archive(Request $request, string $token)
    {
        $data = $request->validate(['archived' => 'required|boolean']);
        $row = $this->owned($request, $token);
        DB::table('proposals')->where('id', $row->id)->update(['archived_at' => $data['archived'] ? ($row->archived_at ?? now()) : null]);

        return $request->boolean('compact') ? response()->noContent() : $this->index($request);
    }

    public function receipts(Request $request, string $token)
    {
        $proposal = $this->owned($request, $token);
        $rows = DB::table('proposal_receipts')->where('proposal_id', $proposal->id)->orderByDesc('id')
            ->get(['id', 'payment_index', 'amount', 'paid_on', 'reference', 'voided_at']);
        $paid = $rows->whereNull('voided_at')->groupBy('payment_index')->map(fn ($group) => $group->sum('amount'))->all();

        $item = $this->serialize($proposal);
        $reconciliation = \App\Support\ProposalPaymentHistory::reconciliation($proposal, $item['snapshot']);
        $summary = \App\Support\ProposalPaymentHistory::paymentSummary($item['snapshot'], \App\Support\ProposalPaymentHistory::apply($paid, $reconciliation['allocations']));
        if ($reconciliation['pending']) {
            $summary['paid'] += $reconciliation['previous'] - array_sum($reconciliation['allocations']);
            $summary['remaining'] = max(0, $item['snapshot']['total'] - $summary['paid']);
        }
        $summary['checkout_available'] = $proposal->accepted_at && !$proposal->archived_at
            && !$this->replacement($proposal, $item)
            && !$reconciliation['pending'];
        $canReconcile = $proposal->accepted_at && !$proposal->archived_at && !$this->replacement($proposal, $item);
        $reconciliation['editable'] = (bool) $canReconcile;

        return response()->json([
            'rows' => $rows,
            'invoices' => DB::table('proposal_invoices')->where('proposal_id', $proposal->id)->latest('id')
                ->select(['id', 'issued_on', 'summary', 'cancelled_at'])->addSelect(['shared_at' => DB::table('proposal_invoice_shares')->select('created_at')
                    ->whereColumn('invoice_id', 'proposal_invoices.id')->whereNull('revoked_at')->latest('id')->limit(1)])
                ->get()->map(fn ($invoice) => [
                    'id' => $invoice->id, 'number' => $this->invoiceNumber($invoice->id), 'issued_on' => $invoice->issued_on,
                    'amount' => json_decode($invoice->summary, true, flags: JSON_THROW_ON_ERROR)['remaining'],
                    'cancelled_at' => $invoice->cancelled_at, 'shared_at' => $invoice->shared_at,
                ]),
            'invoice_share_available' => $proposal->accepted_at && !$proposal->archived_at
                && !$proposal->withdrawn_at && !$this->replacement($proposal, $item),
            'invoice_draft_available' => $summary['checkout_available'] && $summary['remaining'] > 0
                && filled($item['snapshot']['sender_details'] ?? null),
            'reconciliation' => $reconciliation + ['history' => DB::table('proposal_payment_plans')
                ->where('proposal_id', $proposal->id)->latest('id')->limit(10)->get(['created_at', 'allocations'])
                ->map(fn ($plan) => ['created_at' => $plan->created_at, 'total' => array_sum(json_decode($plan->allocations, true, flags: JSON_THROW_ON_ERROR))])],
            'provider_enabled' => \App\Support\ProposalPaymentGateway::enabled(),
            'provider_payments' => DB::table('proposal_provider_payments')->where('proposal_id', $proposal->id)
                ->whereNotNull('external_id')->latest('created_at')->get(['id', 'payment_index', 'amount', 'status', 'confirmation_url', 'refunded_amount', 'review_reason']),
            'summary' => $summary['checkout_available'] ? $this->withPaymentLinks($proposal, $summary) : $summary,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function createProviderPayment(Request $request, string $token, int $payment, \App\Support\ProposalPaymentGateway $gateway)
    {
        abort_unless($gateway::enabled(), 503);
        $data = $request->validate(['request_id' => 'required|uuid', 'remaining' => 'required|integer|min:1']);
        $row = $this->owned($request, $token);
        $item = $this->serialize($row);
        abort_unless($row->accepted_at && !$row->archived_at, 422);
        $this->ensureCurrent($row, $item);
        $summary = $this->publicPayments($row, $item['snapshot'], false);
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
        $row = $this->owned($request, $token);
        $attempt = DB::table('proposal_provider_payments')->where('proposal_id', $row->id)->whereNotNull('external_id')->find($attemptId);
        abort_unless($attempt, 404);
        app(\App\Support\ProposalPaymentSync::class)->sync($attempt, checkRefunds: true);

        return $this->receipts($request, $token);
    }

    public function providerPaymentStatus(string $token, string $attemptId)
    {
        $row = $this->find($token);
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
            $row = $this->owned($request, $token, true);
            $item = $this->serialize($row);
            abort_unless($row->accepted_at && !$row->archived_at, 422);
            $this->ensureCurrent($row, $item);
            $allocations = array_map('intval', $data['allocations']);
            $existing = DB::table('proposal_payment_plans')->where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless((int) $existing->proposal_id === (int) $row->id
                    && json_decode($existing->allocations, true, flags: JSON_THROW_ON_ERROR) === $allocations, 409);

                return;
            }

            $sources = \App\Support\ProposalPaymentHistory::sources($row, $item['snapshot']);
            $paid = DB::table('proposal_receipts')->where('proposal_id', $row->id)->whereNull('voided_at')
                ->selectRaw('payment_index, SUM(amount) AS paid')->groupBy('payment_index')->pluck('paid', 'payment_index')->all();
            $schedule = \App\Support\ProposalPaymentHistory::paymentSummary($item['snapshot'], $paid)['schedule'];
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
            $row = $this->owned($request, $token, true);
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
                && $recorded->reference === ($data['reference'] ?? null);
            if (!$samePayment) {
                throw ValidationException::withMessages(['amount' => 'Этот идентификатор уже использован для другого платежа.']);
            }

            return;
        }
        $index = (int) $data['payment_index'];
        $snapshot = $this->serialize($row)['snapshot'];
        if (isset($snapshot['base_option'])) {
            throw ValidationException::withMessages(['amount' => 'Сначала заказчик должен выбрать вариант сметы.']);
        }
        $schedule = \App\Support\ProposalPaymentHistory::paymentSummary($snapshot, []);
        $payment = $schedule['schedule'][$index] ?? null;
        $paid = DB::table('proposal_receipts')->where('proposal_id', $row->id)->whereNull('voided_at')
            ->selectRaw('payment_index, SUM(amount) AS paid')->groupBy('payment_index')->pluck('paid', 'payment_index')->all();
        $history = \App\Support\ProposalPaymentHistory::reconciliation($row, $snapshot);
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
        $row = $this->owned($request, $token);
        $this->ensureCurrent($row, $this->serialize($row));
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
            $row = $this->owned($request, $token, true);
            $item = $this->serialize($row);
            $this->ensureCurrent($row, $item);
            abort_unless($row->accepted_at && !$row->archived_at, 422);
            abort_if(\App\Support\ProposalPaymentHistory::reconciliation($row, $item['snapshot'])['pending'],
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
        $owner = $this->owner($request);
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
            $summary = $payments[$proposal->id] ??= $this->publicPayments($proposal, $target['snapshot'], false);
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
            $owner = $this->owner($request);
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
                abort_if(\App\Support\ProposalPaymentHistory::reconciliation($proposal, $target['snapshot'])['pending'],
                    422, 'Сначала распределите прежние поступления в КП № '.$proposal->id.'.');
                $exists = DB::table('proposal_receipts')->where('request_id', $entry['request_id'])->exists();
                if ($entry['status'] === 'duplicate' && !$exists) {
                    throw ValidationException::withMessages(['selection' => 'Выбрана повторяющаяся строка '.$entry['line'].'.']);
                }
                $this->recordReceipt($proposal, [
                    'payment_index' => $item['payment_index'], 'amount' => $entry['amount'], 'paid_on' => $entry['date'],
                    'reference' => 'Банк: '.$entry['id'], 'request_id' => $entry['request_id'],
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
                && $this->invoiceNumber((int) $matches[1]) === $entry['invoice']) {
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
                $item = $this->serialize($proposal);
                if (!$this->replacement($proposal, $item)) {
                    $targets[$this->invoiceNumber($invoice->id)] = ['proposal' => $proposal, 'snapshot' => $item['snapshot']];
                }
            }
        }

        return $targets;
    }

    private function bankRows(object $row, string $contents): array
    {
        $invoices = DB::table('proposal_invoices')->where('proposal_id', $row->id)->whereNull('cancelled_at')
            ->pluck('id')->map(fn ($id) => $this->invoiceNumber($id))->all();

        return \App\Support\BankReceiptCsv::read($contents, $row->owner, $invoices);
    }

    public function voidReceipt(Request $request, string $token, int $receipt)
    {
        DB::transaction(function () use ($request, $token, $receipt) {
            $row = $this->owned($request, $token, true);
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

    public function recordView(Request $request, string $token)
    {
        $row = $this->find($token);
        if ($row->owner !== $this->owner($request) && !$row->withdrawn_at && !$row->archived_at) {
            DB::table('proposals')->where('id', $row->id)->whereNull('first_viewed_at')
                ->whereNull('withdrawn_at')->whereNull('archived_at')->update(['first_viewed_at' => now()]);
        }

        return response()->noContent();
    }

    public function sendEmail(Request $request, string $token)
    {
        $data = $request->validate(['email' => 'required|email:rfc|max:254']);
        $row = $this->owned($request, $token);
        abort_if($row->withdrawn_at || $row->archived_at, 422, 'Предложение уже недоступно для отправки.');
        $this->ensureCurrent($row, $this->serialize($row));
        abort_if(!$row->accepted_at && $this->serialize($row)['expired'], 422, 'Срок действия предложения истёк.');
        $attempt = DB::table('proposal_email_attempts')->insertGetId([
            'proposal_id' => $row->id, 'status' => 'queued', 'created_at' => now(),
        ]);
        try {
            \App\Jobs\SendProposalEmail::dispatch((int) $row->id, $data['email'], $attempt);
        } catch (\Throwable $failure) {
            DB::table('proposal_email_attempts')->where('id', $attempt)->update(['status' => 'failed']);
            throw $failure;
        }

        DB::table('proposal_contact_tasks')->where('proposal_id', $row->id)->delete();

        return response()->json(['queued' => true], 202);
    }

    public function savePaymentLink(Request $request, string $token, int $payment)
    {
        $data = $request->validate(['url' => 'present|nullable|url:https|max:2048', 'remaining' => 'required|integer|min:1']);
        DB::transaction(function () use ($request, $token, $payment, $data) {
            $row = $this->owned($request, $token, true);
            abort_unless($row->accepted_at && !$row->archived_at, 422, 'Сначала согласуйте предложение.');
            $this->ensureCurrent($row, $this->serialize($row));
            $summary = $this->publicPayments($row, $this->serialize($row)['snapshot'], false);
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

    public function paymentDocument(string $token, int $payment)
    {
        $row = $this->find($token);
        abort_unless($row->accepted_at && !$row->archived_at, 404);
        $proposal = $this->serialize($row);
        $snapshot = $proposal['snapshot'];
        $summary = $this->publicPayments($row, $snapshot, false);
        abort_if($summary['requires_reconciliation'], 422, 'В предыдущих версиях есть оплаты. Уточните остаток у подрядчика.');
        $entry = $summary['schedule'][$payment] ?? null;
        abort_unless($entry && $entry['remaining'] > 0, 404);
        $this->ensureCurrent($row, $proposal);
        abort_if(empty($snapshot['sender_details']), 422, 'Подрядчику нужно указать платёжные реквизиты.');
        return $this->renderPaymentPdf('estimate-payment-pdf', compact('snapshot', 'entry', 'row', 'payment'),
            'payment-'.$row->id.'-'.($payment + 1).'.pdf');
    }

    public function issueInvoice(Request $request, string $token)
    {
        $data = $request->validate(['request_id' => 'required|uuid', 'remaining' => 'required|integer|min:1']);
        DB::transaction(function () use ($request, $token, $data) {
            $row = $this->owned($request, $token, true);
            $previous = DB::table('proposal_invoices')->where('request_id', $data['request_id'])->first();
            if ($previous) {
                abort_unless((int) $previous->proposal_id === (int) $row->id
                    && json_decode($previous->summary, true, flags: JSON_THROW_ON_ERROR)['remaining'] === (int) $data['remaining'], 409);

                return;
            }

            [$snapshot, $summary] = $this->invoiceData($row);
            abort_unless($summary['remaining'] === (int) $data['remaining'], 409, 'Остаток изменился. Обновите оплаты.');
            abort_if(DB::table('proposal_invoices')->where('proposal_id', $row->id)->whereNull('cancelled_at')->exists(),
                409, 'На эту редакцию уже выпущен счёт. Сначала отмените его, если нужен новый.');
            DB::table('proposal_invoices')->insert([
                'proposal_id' => $row->id, 'request_id' => $data['request_id'], 'issued_on' => today('Europe/Moscow')->toDateString(),
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            ]);
        }, 3);

        return $this->receipts($request, $token);
    }

    public function cancelInvoice(Request $request, string $token, int $invoice)
    {
        DB::transaction(function () use ($request, $token, $invoice) {
            $row = $this->owned($request, $token, true);
            $query = DB::table('proposal_invoices')->where('proposal_id', $row->id)->where('id', $invoice);
            abort_unless((clone $query)->exists(), 404);
            $query->whereNull('cancelled_at')->update(['cancelled_at' => now()]);
        }, 3);

        return $this->receipts($request, $token);
    }

    public function shareInvoice(Request $request, string $token, int $invoice)
    {
        $code = DB::transaction(function () use ($request, $token, $invoice) {
            $row = $this->owned($request, $token, true);
            $stored = DB::table('proposal_invoices')->where('proposal_id', $row->id)->whereNull('cancelled_at')->find($invoice);
            abort_unless($stored, 404);
            abort_unless($row->accepted_at && !$row->archived_at && !$row->withdrawn_at, 422);
            $this->ensureCurrent($row, $this->serialize($row));
            DB::table('proposal_invoice_shares')->where('invoice_id', $invoice)->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
            $code = bin2hex(random_bytes(32));
            DB::table('proposal_invoice_shares')->insert([
                'invoice_id' => $invoice, 'token_hash' => hash('sha256', $code), 'created_at' => now(),
            ]);

            return $code;
        }, 3);

        return response()->json(['url' => route('invoice.client', ['code' => $code], false)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function revokeInvoiceShare(Request $request, string $token, int $invoice)
    {
        DB::transaction(function () use ($request, $token, $invoice) {
            $row = $this->owned($request, $token, true);
            abort_unless(DB::table('proposal_invoices')->where('proposal_id', $row->id)->where('id', $invoice)->exists(), 404);
            DB::table('proposal_invoice_shares')->where('invoice_id', $invoice)->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }, 3);

        return response()->noContent();
    }

    public function clientInvoice(string $code)
    {
        [$row, $invoice, $unavailable] = $this->sharedInvoice($code);
        $data = ['unavailable' => $unavailable, 'pdfPath' => route('invoice.client.pdf', ['code' => $code], false)];
        if (!$unavailable) {
            $snapshot = json_decode($invoice->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $issued = json_decode($invoice->summary, true, flags: JSON_THROW_ON_ERROR);
            $current = $this->publicPayments($row, $snapshot, false);
            $data += [
                'number' => $this->invoiceNumber($invoice->id), 'title' => $snapshot['title'],
                'issuedOn' => \Illuminate\Support\Carbon::parse($invoice->issued_on)->format('d.m.Y'),
                'issuedAmount' => $issued['remaining'], 'remaining' => $current['remaining'],
                'rubles' => fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' руб.',
            ];
        }

        return response()->view('estimate-invoice-share', $data, $unavailable ? 410 : 200, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex',
        ]);
    }

    public function clientInvoicePdf(string $code)
    {
        [$row, $invoice, $unavailable] = $this->sharedInvoice($code);
        abort_if($unavailable, 410);

        return $this->storedInvoicePdf($row, $invoice)->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex');
    }

    private function sharedInvoice(string $code): array
    {
        $share = DB::table('proposal_invoice_shares')->where('token_hash', hash('sha256', $code))->first();
        abort_unless($share, 404);
        $invoice = DB::table('proposal_invoices')->find($share->invoice_id);
        abort_unless($invoice, 404);
        $row = DB::table('proposals')->find($invoice->proposal_id);
        abort_unless($row, 404);
        $reason = match (true) {
            $invoice->cancelled_at !== null => 'Подрядчик отменил счёт.',
            $share->revoked_at !== null => 'Подрядчик отозвал ссылку.',
            !$row->accepted_at || $row->archived_at || $row->withdrawn_at || $this->replacement($row, $this->serialize($row)) !== null
                => 'Смета больше не доступна для оплаты по этому счёту.',
            default => null,
        };

        return [$row, $invoice, $reason];
    }

    public function downloadInvoice(Request $request, string $token, int $invoice)
    {
        $row = $this->owned($request, $token);
        $stored = DB::table('proposal_invoices')->where('proposal_id', $row->id)->find($invoice);
        abort_unless($stored, 404);

        return $this->storedInvoicePdf($row, $stored);
    }

    private function storedInvoicePdf(object $row, object $stored)
    {
        $snapshot = json_decode($stored->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $summary = json_decode($stored->summary, true, flags: JSON_THROW_ON_ERROR);
        $issuedOn = \Illuminate\Support\Carbon::parse($stored->issued_on)->format('d.m.Y');
        $number = $this->invoiceNumber($stored->id);
        $rubles = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' руб.';

        return $this->renderPaymentPdf('estimate-invoice-draft', compact('row', 'snapshot', 'summary', 'issuedOn', 'number', 'rubles'),
            strtolower($number).'.pdf');
    }

    private function invoiceNumber(int $id): string
    {
        return 'INV-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public function invoiceDraft(Request $request, string $token)
    {
        $row = $this->owned($request, $token);
        [$snapshot, $summary] = $this->invoiceData($row);
        $issuedOn = today('Europe/Moscow')->format('d.m.Y');
        $rubles = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' руб.';

        return $this->renderPaymentPdf('estimate-invoice-draft', compact('row', 'snapshot', 'summary', 'issuedOn', 'rubles'),
            'invoice-draft-'.$row->id.'.pdf');
    }

    private function invoiceData(object $row): array
    {
        abort_unless($row->accepted_at && !$row->archived_at && !$row->withdrawn_at, 404);
        $proposal = $this->serialize($row);
        $this->ensureCurrent($row, $proposal);
        $snapshot = $proposal['snapshot'];
        $summary = $this->publicPayments($row, $snapshot, false);
        abort_if($summary['requires_reconciliation'], 422, 'Распределите поступления по актуальному графику.');
        abort_unless($summary['remaining'] > 0, 422, 'Смета полностью оплачена.');
        abort_if(blank($snapshot['sender_details'] ?? null), 422, 'Укажите реквизиты подрядчика.');

        return [$snapshot, $summary];
    }

    private function renderPaymentPdf(string $template, array $data, string $filename)
    {
        $pdf = new Dompdf(new Options(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false]));
        $pdf->setPaper('A4');
        $pdf->loadHtml(view($template, $data)->render(), 'UTF-8');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function publicPayments(object $row, array $snapshot, bool $includeLinks = true): array
    {
        $paid = DB::table('proposal_receipts')->where('proposal_id', $row->id)->whereNull('voided_at')
            ->selectRaw('payment_index, SUM(amount) AS paid')->groupBy('payment_index')->pluck('paid', 'payment_index');
        $summary = \App\Support\ProposalPaymentHistory::reconciledSummary($row, $snapshot, $paid->all());

        return $includeLinks && !$summary['requires_reconciliation'] ? $this->withPaymentLinks($row, $summary) : $summary;
    }


    private function withPaymentLinks(object $row, array $summary): array
    {
        $links = DB::table('proposal_payment_links')->where('proposal_id', $row->id)->get()->keyBy('payment_index');
        foreach ($summary['schedule'] as $index => &$payment) {
            $link = $links->get($index);
            if ($link && (int) $link->remaining === $payment['remaining'] && $payment['remaining'] > 0) {
                $payment['checkout_url'] = $link->url;
            }
        }
        unset($payment);

        return $summary;
    }


    private function costsFor(\Illuminate\Support\Collection $ids): \Illuminate\Support\Collection
    {
        return DB::table('proposal_costs')->whereIntegerInRaw('proposal_id', $ids)
            ->get(['proposal_id', 'line_index', 'unit_cost_cents'])->groupBy('proposal_id');
    }

    private function margin(\Illuminate\Support\Collection $costs, array $snapshot): ?array
    {
        $lines = $snapshot['lines'] ?? [];
        if ($lines === [] || $costs->count() !== count($lines)) {
            return null;
        }

        $cost = $costs->sum(fn ($row) => (int) $row->unit_cost_cents * (int) ($lines[$row->line_index]['quantity'] ?? 0));
        $revenue = (int) ($snapshot['vat_base'] ?? $snapshot['total'] ?? 0);
        $profit = $revenue - $cost;

        return ['revenue' => $revenue, 'cost' => $cost, 'profit' => $profit,
            'percent' => $revenue > 0 ? round($profit * 100 / $revenue, 2) : null];
    }

    private function owned(Request $request, string $token, bool $lock = false): object
    {
        $query = DB::table('proposals')->where('share_token', $token)->where('owner', $this->owner($request));
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        abort_unless($row, 404, 'Предложение не найдено.');
        return $row;
    }

    public function download(Request $request, string $token)
    {
        $proposal = $this->proposalForDownload($request, $token);
        $number = str_pad((string) $proposal['id'], 4, '0', STR_PAD_LEFT);
        $pdf = new Dompdf(new Options([
            'defaultFont' => 'DejaVu Sans',
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
        ]));
        $pdf->loadHtml(view('estimate-pdf', compact('proposal', 'number'))->render(), 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text(49, $canvas->get_height() - 35, "№ $number   •   {PAGE_NUM} / {PAGE_COUNT}",
            $pdf->getFontMetrics()->getFont('DejaVu Sans'), 8, [0.28, 0.38, 0.34]);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="estimate-'.$number.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function spreadsheet(Request $request, string $token, ProposalWorkbook $workbook)
    {
        $proposal = $this->proposalForDownload($request, $token);
        $number = str_pad((string) $proposal['id'], 4, '0', STR_PAD_LEFT);

        return response()->streamDownload(fn () => $workbook->stream($proposal), "estimate-$number.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function proposalForDownload(Request $request, string $token): array
    {
        $proposal = $this->serialize($this->find($token));
        if ($request->query('variant') === 'base' && isset($proposal['snapshot']['base_option'])) {
            $proposal['snapshot'] = $proposal['snapshot']['base_option'];
        }
        unset($proposal['snapshot']['base_option']);
        return $proposal;
    }

    private function find(string $token): object
    {
        $proposal = DB::table('proposals')->where('share_token', $token)->first();
        abort_if($proposal === null, 404, 'Предложение не найдено.');

        return $proposal;
    }

    private function owner(Request $request): string
    {
        if ($request->user()) {
            return 'user:'.$request->user()->id;
        }
        if (!$request->session()->has('proposal_owner')) {
            $request->session()->put('proposal_owner', bin2hex(random_bytes(32)));
        }

        return $request->session()->get('proposal_owner');
    }

    private function serialize(object $row, bool $includeAgreement = false): array
    {
        $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $agreement = $snapshot['_offered_variants'] ?? null;
        unset($snapshot['_offered_variants']);
        $validUntil = $snapshot['valid_until'] ?? null;
        $expired = $validUntil !== null && $validUntil < today('Europe/Moscow')->toDateString();

        return [
            'id' => $row->id,
            'token' => $row->share_token,
            'created_at' => $row->created_at,
            'accepted_at' => $row->accepted_at,
            'accepted_by' => $row->accepted_by,
            'withdrawn_at' => $row->withdrawn_at,
            'revision_of' => $row->revision_of,
            'client_record_id' => $row->client_record_id,
            'revision_comment' => $row->revision_comment,
            'first_viewed_at' => $row->first_viewed_at,
            'change_followups' => json_decode($row->change_followups ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'line_feedback' => json_decode($row->line_feedback ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'revision_requested_at' => $row->revision_requested_at,
            'expired' => $expired,
            'status' => match (true) {
                $row->accepted_at !== null => 'accepted',
                $row->withdrawn_at !== null => 'withdrawn',
                $expired => 'expired',
                $row->revision_requested_at !== null => 'changes',
                default => 'pending',
            },
            'snapshot' => $snapshot,
            ...($includeAgreement && $agreement !== null ? ['offered_variants' => $agreement] : []),
        ];
    }
}
