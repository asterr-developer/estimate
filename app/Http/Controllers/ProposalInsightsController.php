<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProposalInsightsController
{
    public function __invoke(Request $request)
    {
        $today = CarbonImmutable::today('Europe/Moscow');
        $period = $request->validate([
            'from' => 'required_with:to|date_format:Y-m-d',
            'to' => 'required_with:from|date_format:Y-m-d|after_or_equal:from|before_or_equal:'.$today->toDateString(),
        ]);
        $from = isset($period['from']) ? CarbonImmutable::parse($period['from'], 'Europe/Moscow') : $today->subDays(29);
        $to = isset($period['to']) ? CarbonImmutable::parse($period['to'], 'Europe/Moscow') : $today;
        abort_if($from->diffInDays($to) > 365, 422, 'Выберите период не длиннее 366 дней.');

        $cohort = DB::table('proposals')->where('owner', 'user:'.$request->user()->id)
            ->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->addDay()->utc());
        $firstPayments = DB::table('proposal_receipts')->whereNull('voided_at')
            ->whereIn('proposal_id', (clone $cohort)->select('id'))
            ->selectRaw('proposal_id, MIN(created_at) AS first_receipt_at')->groupBy('proposal_id');
        $firstEmails = DB::table('proposal_email_attempts')->where('status', 'sent')->whereNotNull('sent_at')
            ->whereIn('proposal_id', (clone $cohort)->select('id'))
            ->selectRaw('proposal_id, MIN(sent_at) AS first_sent_at')->groupBy('proposal_id');
        $durations = ['opened' => [], 'responded' => [], 'receipt' => []];
        $afterEmail = [];
        $sent = 0;
        $issued = 0;
        foreach ($cohort->leftJoinSub($firstPayments, 'payments', 'payments.proposal_id', '=', 'proposals.id')
            ->leftJoinSub($firstEmails, 'emails', 'emails.proposal_id', '=', 'proposals.id')
            ->select(['proposals.created_at', 'first_viewed_at', 'accepted_at', 'revision_requested_at', 'first_receipt_at', 'first_sent_at'])->cursor() as $row) {
            $issued++;
            if ($row->first_sent_at !== null) {
                $sent++;
                if ($row->first_receipt_at !== null && $row->first_receipt_at >= $row->first_sent_at) {
                    $minutes = CarbonImmutable::parse($row->first_sent_at, 'UTC')
                        ->diffInMinutes(CarbonImmutable::parse($row->first_receipt_at, 'UTC'));
                    $afterEmail[] = (int) round($minutes);
                }
            }
            $responseTimes = array_filter([$row->accepted_at, $row->revision_requested_at]);
            $milestones = [
                'opened' => $row->first_viewed_at,
                'responded' => $responseTimes ? min($responseTimes) : null,
                'receipt' => $row->first_receipt_at,
            ];
            $created = CarbonImmutable::parse($row->created_at, 'UTC');
            foreach ($milestones as $stage => $time) {
                if ($time !== null) {
                    $minutes = $created->diffInMinutes(CarbonImmutable::parse($time, 'UTC'));
                    if ($minutes >= 0) {
                        $durations[$stage][] = (int) round($minutes);
                    }
                }
            }
        }

        return response()->json([
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'issued' => $issued,
            'receipt_after_email' => ['sent' => $sent, 'count' => count($afterEmail), 'median_minutes' => $this->median($afterEmail)],
            'stages' => array_map(fn (array $durations) => [
                'count' => count($durations), 'median_minutes' => $this->median($durations),
            ], $durations),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function median(array $values): ?int
    {
        $count = count($values);
        if ($count === 0) {
            return null;
        }
        sort($values, SORT_NUMERIC);

        return (int) round(($values[intdiv($count - 1, 2)] + $values[intdiv($count, 2)]) / 2);
    }
}
