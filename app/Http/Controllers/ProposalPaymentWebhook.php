<?php

namespace App\Http\Controllers;

use App\Support\ProposalPaymentGateway;
use App\Support\ProposalPaymentSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProposalPaymentWebhook
{
    public function __invoke(Request $request, ProposalPaymentSync $sync)
    {
        $event = $request->input('event');
        $refund = $event === 'refund.succeeded';
        $externalId = $request->input($refund ? 'object.payment_id' : 'object.id');
        if (!in_array($event, ['payment.succeeded', 'payment.canceled', 'refund.succeeded'], true)
            || !is_string($externalId) || !Str::isUuid($externalId)) {
            return response('', 200);
        }
        $attempt = DB::table('proposal_provider_payments')->where('external_id', $externalId)->first();
        if ($attempt) {
            abort_unless(ProposalPaymentGateway::enabled(), 503);
            $sync->sync($attempt, $refund);
        }

        return response('', 200);
    }
}
