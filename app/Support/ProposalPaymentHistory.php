<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ProposalPaymentHistory
{
    public static function sources(object $row, array $snapshot): array
    {
        $ids = [];
        while ($row->revision_of && ($snapshot['change_type'] ?? null) !== 'additional_work') {
            $parent = DB::table('proposals')->where('owner', $row->owner)->find($row->revision_of);
            if (!$parent || in_array($parent->id, $ids, true)) {
                break;
            }
            $snapshot = json_decode($parent->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $ids[] = $parent->id;
            $row = $parent;
        }

        return $ids === [] ? [] : DB::table('proposal_receipts')
            ->whereIn('proposal_id', $ids)->whereNull('voided_at')->orderBy('id')
            ->get(['id', 'amount'])->mapWithKeys(fn ($row) => [(int) $row->id => (int) $row->amount])->all();
    }

    public static function reconciliation(object $row, array $snapshot): array
    {
        $sources = self::sources($row, $snapshot);
        $plan = $sources ? DB::table('proposal_payment_plans')->where('proposal_id', $row->id)->latest('id')->first() : null;

        return self::matchPlan($sources, $plan);
    }

    /** @param Collection<int, object> $rows Proposals for one owner. */
    public static function batchReconciliations(string $owner, Collection $rows, array $snapshots = []): array
    {
        $known = $rows->keyBy('id')->all();
        $frontier = $rows;
        $parents = [];

        while ($frontier->isNotEmpty()) {
            $missing = [];
            foreach ($frontier as $row) {
                if (!$row->revision_of) {
                    continue;
                }
                $snapshot = $snapshots[$row->id] ?? json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
                if (($snapshot['change_type'] ?? null) === 'additional_work') {
                    continue;
                }
                $parents[$row->id] = $row->revision_of;
                if (!array_key_exists($row->revision_of, $known)) {
                    $missing[] = $row->revision_of;
                    $known[$row->revision_of] = null;
                }
            }

            $frontier = $missing === [] ? collect() : DB::table('proposals')->where('owner', $owner)
                ->whereIntegerInRaw('id', $missing)->get(['id', 'revision_of', 'snapshot']);
            foreach ($frontier as $parent) {
                $known[$parent->id] = $parent;
            }
        }

        $receiptRows = $parents === [] ? collect() : DB::table('proposal_receipts')
            ->whereIntegerInRaw('proposal_id', array_values(array_unique($parents)))->whereNull('voided_at')
            ->get(['id', 'proposal_id', 'amount'])->groupBy('proposal_id');
        $sources = [];
        foreach ($rows as $row) {
            $seen = [];
            $id = $row->id;
            $entries = [];
            while (isset($parents[$id], $known[$parents[$id]]) && !isset($seen[$parents[$id]])) {
                $id = $parents[$id];
                $seen[$id] = true;
                foreach ($receiptRows[$id] ?? [] as $receipt) {
                    $entries[(int) $receipt->id] = (int) $receipt->amount;
                }
            }
            if ($entries !== []) {
                ksort($entries, SORT_NUMERIC);
                $sources[$row->id] = $entries;
            }
        }

        $plans = $sources === [] ? collect() : DB::table('proposal_payment_plans')
            ->whereIn('id', DB::table('proposal_payment_plans')->whereIntegerInRaw('proposal_id', array_keys($sources))
                ->selectRaw('MAX(id)')->groupBy('proposal_id'))
            ->get(['proposal_id', 'sources', 'allocations'])->keyBy('proposal_id');
        $reconciliations = [];
        foreach ($rows as $row) {
            $reconciliations[$row->id] = self::matchPlan($sources[$row->id] ?? [], $plans->get($row->id));
        }

        return $reconciliations;
    }

    private static function matchPlan(array $sources, ?object $plan): array
    {
        $previous = array_sum($sources);
        $allocations = $plan && json_decode($plan->sources, true, flags: JSON_THROW_ON_ERROR) === $sources
            ? json_decode($plan->allocations, true, flags: JSON_THROW_ON_ERROR)
            : [];

        return ['previous' => $previous, 'allocations' => $allocations, 'pending' => $previous !== array_sum($allocations)];
    }

    public static function apply(array $paid, array $allocations): array
    {
        foreach ($allocations as $index => $amount) {
            $paid[$index] = (int) ($paid[$index] ?? 0) + $amount;
        }

        return $paid;
    }

    public static function reconciledSummary(object $row, array $snapshot, array $paid, ?array $reconciliation = null): array
    {
        $reconciliation ??= self::reconciliation($row, $snapshot);
        $summary = self::paymentSummary($snapshot, self::apply($paid, $reconciliation['allocations']));
        $summary['requires_reconciliation'] = $reconciliation['pending'];
        if ($reconciliation['pending']) {
            $summary['paid'] += $reconciliation['previous'] - array_sum($reconciliation['allocations']);
            $summary['remaining'] = max(0, $snapshot['total'] - $summary['paid']);
            $summary['schedule'] = [];
        }

        return $summary;
    }

    public static function paymentSummary(array $snapshot, array $paid): array
    {
        $schedule = $snapshot['payments'] ?? [];
        if ($schedule === []) {
            $advance = $snapshot['advance'] ?? 0;
            $schedule = $advance > 0 ? [['label' => 'Аванс', 'amount' => $advance]] : [];
            if ($snapshot['total'] > $advance || $schedule === []) {
                $schedule[] = ['label' => $advance > 0 ? 'Остаток' : 'Оплата по смете', 'amount' => $snapshot['total'] - $advance];
            }
        }
        $today = today('Europe/Moscow')->toDateString();
        foreach ($schedule as $index => &$payment) {
            $payment['paid'] = (int) ($paid[$index] ?? 0);
            $payment['remaining'] = max(0, $payment['amount'] - $payment['paid']);
            $payment['overdue'] = $payment['remaining'] > 0 && !empty($payment['due_on']) && $payment['due_on'] < $today;
        }
        unset($payment);
        return ['paid' => array_sum(array_column($schedule, 'paid')), 'remaining' => array_sum(array_column($schedule, 'remaining')),
            'schedule' => $schedule];
    }

    public static function currentSummary(object $row, array $snapshot, bool $includeLinks = true): array
    {
        $paid = DB::table('proposal_receipts')->where('proposal_id', $row->id)->whereNull('voided_at')
            ->selectRaw('payment_index, SUM(amount) AS paid')->groupBy('payment_index')->pluck('paid', 'payment_index');
        $summary = self::reconciledSummary($row, $snapshot, $paid->all());

        return $includeLinks && !$summary['requires_reconciliation'] ? self::withPaymentLinks($row, $summary) : $summary;
    }

    public static function withPaymentLinks(object $row, array $summary): array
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
}
