<?php

namespace App\Jobs;

use App\Http\Controllers\ProposalInvoiceController;
use App\Support\InvoiceShare;
use App\Support\ProposalAccess;
use App\Support\ProposalPaymentHistory;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

final class SendInvoiceEmail implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $attemptId, private string $recipient, private string $code) {}

    public function handle(): void
    {
        if (!$this->transition('queued', 'sending')) {
            return;
        }

        $attempt = DB::table('invoice_email_attempts')->find($this->attemptId);
        $share = $attempt ? InvoiceShare::active()->find($attempt->share_id) : null;
        $invoice = $share ? DB::table('proposal_invoices')->whereNull('cancelled_at')->find($share->invoice_id) : null;
        $row = $invoice ? DB::table('proposals')->whereNotNull('accepted_at')
            ->whereNull('archived_at')->whereNull('withdrawn_at')->find($invoice->proposal_id) : null;
        if (!$row || ProposalAccess::replacement($row, $snapshot = ProposalAccess::snapshot($row))) {
            $this->transition('sending', 'cancelled');

            return;
        }

        $summary = ProposalPaymentHistory::currentSummary($row, $snapshot, false);
        if ($summary['requires_reconciliation'] || $summary['remaining'] <= 0) {
            $this->transition('sending', 'cancelled');

            return;
        }

        $number = ProposalInvoiceController::number($invoice->id);
        $subject = ($attempt->kind === 'reminder' ? 'Напоминание об оплате счёта ' : 'Счёт на оплату ').$number;
        $link = rtrim(config('app.url'), '/').route('invoice.client', ['code' => $this->code], false);
        $body = "Здравствуйте!\n\n".$subject.".\nОстаток к оплате: "
            .number_format($summary['remaining'] / 100, 2, ',', ' ')." ₽.\n";
        if ($attempt->kind === 'reminder') {
            foreach ($summary['schedule'] as $entry) {
                if ($entry['remaining'] > 0 && !empty($entry['due_on'])) {
                    $body .= $entry['label'].': '.number_format($entry['remaining'] / 100, 2, ',', ' ')
                        .' ₽ до '.\Illuminate\Support\Carbon::parse($entry['due_on'])->format('d.m.Y').".\n";
                }
            }
        }

        Mail::raw($body."\nОткрыть счёт: ".$link, fn ($message) => $message->to($this->recipient)->subject($subject));
        $this->transition('sending', config('mail.default') === 'log' ? 'logged' : 'sent');
    }

    public function failed(?\Throwable $failure): void
    {
        $this->transition('sending', 'unknown');
        $this->transition('queued', 'failed');
    }

    private function transition(string $from, string $to): int
    {
        return DB::table('invoice_email_attempts')->where('id', $this->attemptId)->where('status', $from)
            ->update(['status' => $to, 'sent_at' => $to === 'sent' ? now() : null]);
    }
}
