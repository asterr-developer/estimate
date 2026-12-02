<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class ProposalReminders
{
    public function deliver(): int
    {
        $owner = (int) config('miniapp.owner_id');
        $chat = config('miniapp.reminder_chat_id');
        $token = config('miniapp.token');
        if (!$owner || !$chat || !$token) {
            return 0;
        }

        $today = today('Europe/Moscow');
        $start = $today->toDateString();
        $end = $today->copy()->addDays(3)->toDateString();
        $sent = 0;
        DB::table('proposals')->where('owner', 'user:'.$owner)->whereNull('archived_at')->whereNull('withdrawn_at')
            ->chunkById(100, function ($rows) use ($start, $end, $chat, $token, &$sent) {
                $ids = $rows->pluck('id');
                $paid = DB::table('proposal_receipts')->whereIntegerInRaw('proposal_id', $ids)->whereNull('voided_at')
                    ->selectRaw('proposal_id, payment_index, SUM(amount) as paid')->groupBy('proposal_id', 'payment_index')
                    ->get()->groupBy('proposal_id');
                $children = DB::table('proposals')->whereIntegerInRaw('revision_of', $ids)->whereNull('withdrawn_at')
                    ->where('owner', $rows->first()->owner)->get(['revision_of', 'snapshot', 'accepted_at'])->groupBy('revision_of');

                foreach ($rows as $row) {
                    $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
                    $number = 'КП-'.str_pad((string) $row->id, 4, '0', STR_PAD_LEFT);
                    $until = $snapshot['valid_until'] ?? null;
                    $revisions = $children->get($row->id, collect())->filter(fn ($child) =>
                        (json_decode($child->snapshot, true, flags: JSON_THROW_ON_ERROR)['change_type'] ?? null) !== 'additional_work');
                    $events = [];

                    if ($row->accepted_at) {
                        $events['accepted:'.$row->accepted_at] = 'Клиент согласовал '.$number.'.';
                        if (!$revisions->contains(fn ($child) => $child->accepted_at !== null)) {
                            $amounts = $paid->get($row->id, collect())->pluck('paid', 'payment_index');
                            foreach ($snapshot['payments'] ?? [] as $index => $payment) {
                                $due = $payment['due_on'] ?? null;
                                if ($due && $due < $start && $payment['amount'] > (int) ($amounts[$index] ?? 0)) {
                                    $events["overdue:$index:$due"] = $number.': просрочен платёж №'.($index + 1).'.';
                                }
                            }
                        }
                    } elseif ($revisions->isEmpty()) {
                        if ($row->revision_requested_at) {
                            $events['changes:'.$row->revision_requested_at] = 'Клиент запросил правки к '.$number.'.';
                        }
                        if ($until && $until >= $start && $until <= $end) {
                            $events['expiry:'.$until] = $number.' действует до '.$until.'.';
                        }
                    }

                    foreach ($events as $event => $message) {
                        $sent += (int) $this->send((int) $row->id, $event, $message, $token, (string) $chat);
                    }
                }
            });

        return $sent;
    }

    private function send(int $proposal, string $event, string $message, string $token, string $chat): bool
    {
        $key = hash('sha256', $proposal.':'.$event);
        if (!DB::table('proposal_reminder_deliveries')->insertOrIgnore([
            'event_key' => $key, 'proposal_id' => $proposal, 'status' => 'claimed', 'created_at' => now(),
        ])) {
            return false;
        }

        try {
            $response = Http::connectTimeout(4)->timeout(10)->post('https://api.telegram.org/bot'.$token.'/sendMessage', [
                'chat_id' => $chat, 'text' => $message,
            ]);
            $status = $response->successful() && $response->json('ok') === true ? 'sent'
                : ($response->serverError() ? 'unknown' : 'failed');
        } catch (Throwable) {
            $status = 'unknown';
        }

        DB::table('proposal_reminder_deliveries')->where('event_key', $key)->update(['status' => $status]);

        return $status === 'sent';
    }
}
