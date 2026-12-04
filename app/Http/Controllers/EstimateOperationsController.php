<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class EstimateOperationsController
{
    public function __invoke(Request $request)
    {
        $owner = 'user:'.$request->user()->id;
        $mail = DB::table('proposal_email_attempts as attempt')->join('proposals as proposal', 'proposal.id', '=', 'attempt.proposal_id')
            ->where('proposal.owner', $owner)->latest('attempt.id')->limit(15)
            ->get(['attempt.id', 'attempt.status', 'attempt.created_at', 'proposal.id as proposal_id']);
        $telegram = DB::table('proposal_reminder_deliveries as delivery')->join('proposals as proposal', 'proposal.id', '=', 'delivery.proposal_id')
            ->where('proposal.owner', $owner)->latest('delivery.created_at')->limit(15)
            ->get(['delivery.status', 'delivery.created_at', 'proposal.id as proposal_id']);

        $scheduler = Cache::get('estimate:scheduler:last_seen');
        $worker = config('queue.default') === 'sync' ? null : Cache::get('estimate:worker:last_seen');
        $schedulerActive = $scheduler && Carbon::parse($scheduler)->gte(now()->subMinutes(15));
        $workerActive = $worker && Carbon::parse($worker)->gte(now()->subMinutes(20));

        return response()->json([
            'scheduler_checked_at' => $scheduler, 'scheduler_active' => (bool) $schedulerActive,
            'worker_checked_at' => $worker, 'worker_active' => (bool) $workerActive,
            'queue_sync' => config('queue.default') === 'sync',
            'mail' => $mail, 'telegram' => $telegram,
        ])->header('Cache-Control', 'private, no-store');
    }
}
