<?php

namespace App\Http\Controllers;

use App\Jobs\SendInvoiceEmail;
use App\Support\InvoiceShare;
use App\Support\ProposalAccess;
use App\Support\ProposalPaymentHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InvoiceEmailController extends Controller
{
    public function __invoke(Request $request, string $token, int $invoice)
    {
        $data = $request->validate([
            'email' => 'required|email:rfc|max:254',
            'kind' => 'required|in:invoice,reminder',
            'request_id' => 'required|uuid',
        ]);
        $recipient = trim($data['email']);
        $hash = hash('sha256', $recipient);
        [$attemptId, $code] = DB::transaction(function () use ($request, $token, $invoice, $data, $hash) {
            $row = ProposalAccess::owned($request, $token, true);
            $stored = DB::table('proposal_invoices')->where('proposal_id', $row->id)->find($invoice);
            abort_unless($stored, 404);
            $prior = DB::table('invoice_email_attempts')->where('request_id', $data['request_id'])->first();
            if ($prior) {
                abort_unless((int) $prior->invoice_id === $invoice && $prior->kind === $data['kind']
                    && hash_equals($prior->recipient_hash, $hash), 409);

                return [(int) $prior->id, null];
            }

            abort_unless(!$stored->cancelled_at && $row->accepted_at && !$row->archived_at && !$row->withdrawn_at,
                422, 'Счёт недоступен для отправки.');
            $snapshot = ProposalAccess::snapshot($row);
            ProposalAccess::ensureCurrent($row, $snapshot);
            $summary = ProposalPaymentHistory::currentSummary($row, $snapshot, false);
            abort_if($summary['requires_reconciliation'], 422, 'Сначала распределите прежние поступления.');
            abort_unless($summary['remaining'] > 0, 422, 'Счёт уже оплачен.');

            if ($data['kind'] === 'reminder') {
                $recent = DB::table('invoice_email_attempts')->where('invoice_id', $invoice)->where('kind', 'reminder')
                    ->whereIn('status', ['queued', 'sending', 'sent', 'logged', 'unknown'])
                    ->where('created_at', '>', now()->subHours(24))->latest('created_at')->value('created_at');
                if ($recent !== null) {
                    $retryAfter = max(1, \Illuminate\Support\Carbon::parse($recent)->addHours(24)->timestamp - now()->timestamp);
                    abort(429, 'Следующее напоминание по этому счёту можно отправить через 24 часа после предыдущего.', [
                        'Retry-After' => (string) $retryAfter,
                    ]);
                }
            }

            [$shareId, $code] = InvoiceShare::issue($invoice);
            $attemptId = DB::table('invoice_email_attempts')->insertGetId([
                'invoice_id' => $invoice, 'share_id' => $shareId, 'request_id' => $data['request_id'],
                'kind' => $data['kind'], 'recipient_hash' => $hash, 'status' => 'queued', 'created_at' => now(),
            ]);

            return [$attemptId, $code];
        }, 3);

        if ($code !== null) {
            try {
                SendInvoiceEmail::dispatch($attemptId, $recipient, $code);
            } catch (\Throwable $failure) {
                DB::table('invoice_email_attempts')->where('id', $attemptId)->where('status', 'queued')
                    ->update(['status' => 'failed']);
                throw $failure;
            }
        }

        return response()->json(['status' => DB::table('invoice_email_attempts')->where('id', $attemptId)->value('status')], 202)
            ->header('Cache-Control', 'private, no-store');
    }
}
