<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class ProposalTaskFeed
{
    public function build(string $owner, ?int $userId, bool $countsOnly): array
    {
        $day = today('Europe/Moscow');
        $today = $day->toDateString();
        $horizon = $day->copy()->addDays(3)->toDateString();
        $columns = ['title', 'client', 'valid_until', 'change_type', 'payments', 'total', 'advance'];
        $paths = implode(', ', array_fill(0, count($columns), 'JSON_EXTRACT(snapshot, ?)'));
        $rows = DB::table('proposals')->where('owner', $owner)->orderByDesc('id')
            ->select(['id', 'share_token as token', 'revision_of', 'archived_at', 'accepted_at', 'withdrawn_at',
                'revision_requested_at', 'first_viewed_at'])
            ->selectRaw("JSON_ARRAY($paths) as task_snapshot", array_map(fn ($column) => '$.'.$column, $columns))
            ->get();

        $snapshots = $rows->mapWithKeys(fn ($row) => [
            $row->id => array_combine($columns, json_decode($row->task_snapshot, true, flags: JSON_THROW_ON_ERROR)),
        ]);
        $byRevision = $rows->whereNotNull('revision_of')->groupBy('revision_of');
        $active = $rows->whereNull('archived_at');
        $states = $rows->mapWithKeys(fn ($row) => [$row->id => $this->status($row, $snapshots[$row->id], $today)]);
        $result = ['changes' => [], 'expiring' => [], 'stale' => [], 'overdue' => [], 'contacts' => []];
        $due = collect();
        $contactRows = collect();

        foreach ($active as $row) {
            $snapshot = $snapshots[$row->id];
            $children = $byRevision->get($row->id, collect());
            $status = $states[$row->id];
            $deadline = $snapshot['valid_until'] ?? null;
            if ($status === 'changes' && !$children->contains(fn ($child) => !in_array($states[$child->id], ['withdrawn', 'expired'], true))) {
                $result['changes'][] = $countsOnly ? [] : $this->item($row, $snapshot);
            }
            if (in_array($status, ['pending', 'changes'], true) && $deadline !== null && $deadline >= $today && $deadline <= $horizon) {
                $result['expiring'][] = $countsOnly ? [] : $this->item($row, $snapshot);
            }

            $revisions = $children->filter(fn ($child) => ($snapshots[$child->id]['change_type'] ?? null) === 'revision'
                && ($snapshots[$child->id]['client'] ?? null) === ($snapshot['client'] ?? null));
            if ($status === 'accepted' && !$revisions->contains(fn ($child) => $child->accepted_at !== null && $child->withdrawn_at === null)
                && collect($snapshot['payments'] ?? [])->contains(fn ($entry) => !empty($entry['due_on']) && $entry['due_on'] < $today)) {
                $due->push($row);
            }
            if (!$countsOnly && $userId !== null && $status === 'pending'
                && !$revisions->contains(fn ($child) => $child->archived_at === null && $states[$child->id] !== 'withdrawn')) {
                $contactRows->push($row);
            }
        }

        if ($due->isNotEmpty()) {
            $totals = DB::table('proposal_receipts')->whereIntegerInRaw('proposal_id', $due->pluck('id'))->whereNull('voided_at')
                ->select('proposal_id', 'payment_index')->selectRaw('SUM(amount) as paid')
                ->groupBy('proposal_id', 'payment_index')->get()->groupBy('proposal_id');
            $reconciliations = ProposalPaymentHistory::batchReconciliations($owner, $due, $snapshots->all());
            foreach ($due as $row) {
                $snapshot = $snapshots[$row->id];
                $payments = ProposalPaymentHistory::reconciledSummary(
                    $row, $snapshot, $totals->get($row->id, collect())->pluck('paid', 'payment_index')->all(), $reconciliations[$row->id],
                );
                foreach ($payments['schedule'] as $index => $payment) {
                    if ($payment['overdue']) {
                        $result['overdue'][] = $countsOnly ? [] : $this->item($row, $snapshot) + [
                            'payment' => array_intersect_key($payment, array_flip(['label', 'remaining', 'due_on'])),
                            'taskKey' => $row->id.':'.$index,
                        ];
                    }
                }
            }
        }

        if ($userId !== null) {
            $stale = DB::table('workspace_records')->where('user_id', $userId)->where('kind', 'drafts')
                ->where('updated_at', '<', $day->copy()->subDays(6)->utc())->orderBy('updated_at');
            $result['stale'] = $countsOnly ? $stale->count() : $stale->get(['id', 'updated_at', 'payload'])
                ->map(fn ($draft) => [
                    'id' => $draft->id, 'updated_at' => $draft->updated_at,
                    'data' => array_intersect_key(json_decode($draft->payload, true, flags: JSON_THROW_ON_ERROR), ['title' => true, 'client' => true]),
                ])->all();
        }
        if ($countsOnly) {
            unset($result['contacts']);

            return array_map(fn ($value) => is_array($value) ? count($value) : $value, $result);
        }

        if ($contactRows->isNotEmpty()) {
            $ids = $contactRows->pluck('id');
            $emails = DB::table('proposal_email_attempts')->whereIn('id', DB::table('proposal_email_attempts')
                ->whereIntegerInRaw('proposal_id', $ids)->selectRaw('MAX(id)')->groupBy('proposal_id'))->pluck('status', 'proposal_id');
            $contacts = DB::table('proposal_contact_tasks')->whereIntegerInRaw('proposal_id', $ids)->get()->keyBy('proposal_id');
            foreach ($contactRows as $row) {
                $result['contacts'][] = $this->item($row, $snapshots[$row->id]) + [
                    'email_status' => $emails->get($row->id),
                    'first_viewed_at' => $row->first_viewed_at,
                    'contact_task' => $contacts->get($row->id),
                ];
            }
        }

        usort($result['expiring'], fn ($first, $second) => $first['snapshot']['valid_until'] <=> $second['snapshot']['valid_until']);
        usort($result['overdue'], fn ($first, $second) => $first['payment']['due_on'] <=> $second['payment']['due_on']);

        return $result;
    }

    private function status(object $row, array $snapshot, string $today): string
    {
        return match (true) {
            $row->accepted_at !== null => 'accepted',
            $row->withdrawn_at !== null => 'withdrawn',
            isset($snapshot['valid_until']) && $snapshot['valid_until'] < $today => 'expired',
            $row->revision_requested_at !== null => 'changes',
            default => 'pending',
        };
    }

    private function item(object $row, array $snapshot): array
    {
        return ['id' => $row->id, 'token' => $row->token, 'snapshot' => array_intersect_key(
            array_filter($snapshot, fn ($value) => $value !== null), ['title' => true, 'client' => true, 'valid_until' => true],
        )];
    }
}
