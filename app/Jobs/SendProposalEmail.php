<?php

namespace App\Jobs;

use App\Support\ProposalReplacement;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendProposalEmail implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $proposalId, public string $recipient, public int $attemptId) {}

    public function handle(): void
    {
        $row = DB::table('proposals')->whereNull('withdrawn_at')->whereNull('archived_at')->find($this->proposalId);
        $snapshot = $row ? json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR) : null;
        $validUntil = $snapshot['valid_until'] ?? null;
        if (!$row || ProposalReplacement::find($row, $snapshot['client'])
            || (!$row->accepted_at && $validUntil !== null && $validUntil < today('Europe/Moscow')->toDateString())) {
            DB::table('proposal_email_attempts')->where('id', $this->attemptId)
                ->where('status', 'queued')->update(['status' => 'cancelled']);

            return;
        }

        if (!DB::table('proposal_email_attempts')->where('id', $this->attemptId)
            ->where('status', 'queued')->update(['status' => 'sending'])) {
            return;
        }

        $link = rtrim(config('app.url'), '/').'/p/'.$row->share_token;
        $number = 'КП-'.str_pad((string) $row->id, 4, '0', STR_PAD_LEFT);
        Mail::raw("Здравствуйте!\n\nКоммерческое предложение ".$number.": ".$link, function ($mail) use ($number) {
            $mail->to($this->recipient)->subject('Коммерческое предложение '.$number);
        });
        $this->setStatus(config('mail.default') === 'log' ? 'logged' : 'sent');
    }

    public function failed(?\Throwable $failure): void
    {
        $attempt = DB::table('proposal_email_attempts')->where('id', $this->attemptId);
        $attempt->clone()->where('status', 'sending')->update(['status' => 'unknown']);
        $attempt->where('status', 'queued')->update(['status' => 'failed']);
    }

    private function setStatus(string $status): void
    {
        DB::table('proposal_email_attempts')->where('id', $this->attemptId)->where('status', 'sending')
            ->update(['status' => $status, 'sent_at' => $status === 'sent' ? now() : null]);
    }
}
