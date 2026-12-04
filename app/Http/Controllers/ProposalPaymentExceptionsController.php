<?php

namespace App\Http\Controllers;

use App\Support\ProposalPaymentGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProposalPaymentExceptionsController
{
    public function __invoke(Request $request)
    {
        $request->validate(['page' => 'sometimes|integer|min:1|max:10000']);
        $items = DB::table('proposal_provider_payments as attempt')
            ->join('proposals as proposal', 'proposal.id', '=', 'attempt.proposal_id')
            ->where('proposal.owner', 'user:'.$request->user()->id)
            ->where('attempt.status', 'review')->latest('attempt.created_at')->orderByDesc('attempt.id')
            ->simplePaginate(25, ['attempt.id', 'attempt.amount', 'attempt.review_reason', 'attempt.created_at',
                'proposal.id as proposal_id', 'proposal.share_token as token']);

        return response()->json([
            'items' => $items->items(),
            'page' => $items->currentPage(),
            'has_more' => $items->hasMorePages(),
            'sync_available' => ProposalPaymentGateway::enabled(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
