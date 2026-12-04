<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class ProposalPaymentSync
{
    public function __construct(private ProposalPaymentGateway $gateway) {}

    public function sync(object $attempt, bool $checkRefunds = false): void
    {
        if ($attempt->status === 'cancelled' || (!$checkRefunds && $attempt->status === 'recorded')) {
            return;
        }

        DB::table('proposal_provider_payments')->where('id', $attempt->id)->update(['checked_at' => now()]);
        $remote = $this->gateway->fetch($attempt->external_id);

        DB::transaction(function () use ($attempt, $remote, $checkRefunds) {
            $row = DB::table('proposals')->lockForUpdate()->find($attempt->proposal_id);
            $query = DB::table('proposal_provider_payments')->where('id', $attempt->id);
            $current = $query->lockForUpdate()->first();
            if (!$row || !$current || $current->status === 'cancelled') {
                return;
            }

            $result = $current->status === 'recorded' ? ['status' => 'recorded', 'review_reason' => null]
                : $this->resolveStatus($row, $current, $remote);
            $refunded = $remote['refunded_amount'] ?? null;
            if ($checkRefunds && $result['status'] === 'recorded' && ($remote['status'] ?? null) === 'succeeded'
                && ($remote['paid'] ?? false) === true && ($remote['id'] ?? null) === $current->external_id
                && ProposalPaymentGateway::matches($current, $remote) && ($refunded['currency'] ?? null) === 'RUB'
                && is_string($refunded['value'] ?? null) && preg_match('/^(\d{1,12})\.(\d{2})$/D', $refunded['value'], $parts)) {
                $cents = (int) $parts[1] * 100 + (int) $parts[2];
                if ($cents <= $current->amount) {
                    $result['refunded_amount'] = max($cents, (int) $current->refunded_amount);
                }
            }
            $query->update($result);
        }, 3);
    }

    private function resolveStatus(object $row, object $attempt, array $remote): array
    {
        if (!ProposalPaymentGateway::matches($attempt, $remote) || ($remote['id'] ?? null) !== $attempt->external_id) {
            return ['status' => 'review', 'review_reason' => 'provider_mismatch'];
        }

        $status = $remote['status'] ?? '';
        if ($status !== 'succeeded' || ($remote['paid'] ?? false) !== true) {
            return ['status' => $status === 'canceled' ? 'cancelled' : 'pending', 'review_reason' => null];
        }

        $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $paid = DB::table('proposal_receipts')->where('proposal_id', $row->id)->whereNull('voided_at')
            ->selectRaw('payment_index, SUM(amount) AS paid')->groupBy('payment_index')->pluck('paid', 'payment_index')->all();
        $summary = ProposalPaymentHistory::reconciledSummary($row, $snapshot, $paid);

        if (!$row->accepted_at || $row->archived_at || $row->withdrawn_at || ProposalReplacement::find($row, $snapshot['client'])) {
            return ['status' => 'review', 'review_reason' => 'stale_proposal'];
        }
        if (($summary['schedule'][$attempt->payment_index]['remaining'] ?? null) !== (int) $attempt->amount) {
            return ['status' => 'review', 'review_reason' => 'changed_balance'];
        }

        return ['status' => 'recorded', 'review_reason' => null];
    }
}
