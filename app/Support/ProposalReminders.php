<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class ProposalReminders
{
    public function deliver(): int
    {
        $token = config('miniapp.token');
        if (!$token) {
            return 0;
        }

        $chats = self::ownerChats();

        $today = today('Europe/Moscow');
        $start = $today->toDateString();
        $end = $today->copy()->addDays(3)->toDateString();
        $sent = 0;
        DB::table('proposals')->where(function ($query) use ($chats) {
            $query->whereIn('owner', array_keys($chats))
                ->orWhereIn('id', DB::table('mini_requests')->whereNotNull('proposal_id')->select('proposal_id'));
        })->whereNull('archived_at')->whereNull('withdrawn_at')
            ->chunkById(100, function ($rows) use ($start, $end, $today, $chats, $token, &$sent) {
                $ids = $rows->pluck('id');
                $paid = DB::table('proposal_receipts')->whereIntegerInRaw('proposal_id', $ids)->whereNull('voided_at')
                    ->selectRaw('proposal_id, payment_index, SUM(amount) as paid')->groupBy('proposal_id', 'payment_index')
                    ->get()->groupBy('proposal_id');
                $children = DB::table('proposals')->whereIntegerInRaw('revision_of', $ids)->whereNull('withdrawn_at')
                    ->get(['revision_of', 'owner', 'snapshot', 'accepted_at'])->groupBy('revision_of');

                $visitors = DB::table('mini_requests')->whereIntegerInRaw('proposal_id', $ids)
                    ->orderBy('id')->get(['proposal_id', 'user_id', 'visitor'])->groupBy('proposal_id');

                foreach ($rows as $row) {
                    $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
                    $number = 'КП-'.str_pad((string) $row->id, 4, '0', STR_PAD_LEFT);
                    $until = $snapshot['valid_until'] ?? null;
                    $revisions = $children->get($row->id, collect())->filter(fn ($child) =>
                        $child->owner === $row->owner && (json_decode($child->snapshot, true, flags: JSON_THROW_ON_ERROR)['change_type'] ?? null) !== 'additional_work');
                    $chat = $chats[$row->owner] ?? null;
                    $visitor = $visitors->get($row->id, collect())->first(fn ($thread) =>
                        'user:'.$thread->user_id === $row->owner && preg_match('/^tg:[0-9]+$/D', $thread->visitor));
                    $clientChat = $visitor ? substr($visitor->visitor, 3) : null;

                    $events = [];

                    if ($row->accepted_at) {
                        $events['accepted:'.$row->accepted_at] = 'Клиент согласовал '.$number.'.';
                        $reconciliation = ProposalPaymentHistory::reconciliation($row, $snapshot);
                        if (!$revisions->contains(fn ($child) => $child->accepted_at !== null) && !$reconciliation['pending']) {
                            $amounts = ProposalPaymentHistory::apply(
                                $paid->get($row->id, collect())->pluck('paid', 'payment_index')->all(),
                                $reconciliation['allocations'],
                            );
                            foreach ($snapshot['payments'] ?? [] as $index => $payment) {
                                $due = $payment['due_on'] ?? null;
                                $remaining = $payment['amount'] - (int) ($amounts[$index] ?? 0);
                                if (!$due || $remaining <= 0) {
                                    continue;
                                }
                                $days = (int) $today->diffInDays(\Illuminate\Support\Carbon::parse($due, 'Europe/Moscow'));
                                if ($days < 0) {
                                    $week = intdiv(-$days - 1, 7);
                                    $events[$week === 0 ? "overdue:$index:$due" : "overdue:$index:$due:$week"] =
                                        $number.': просрочен платёж №'.($index + 1).'.';
                                }
                                if ($clientChat && ($days === 3 || $days === 0 || ($days < 0 && (-$days - 1) % 7 === 0))) {
                                    $url = rtrim(config('app.url'), '/').'/p/'.$row->share_token;
                                    $message = $number.': '.$payment['label'].'. Остаток: '
                                        .number_format($remaining / 100, 2, ',', ' ').' ₽. Срок: '.$due.".\n".$url;
                                    $sent += (int) $this->send((int) $row->id, "client:$index:$due:$days", $message, $token, $clientChat);
                                }
                            }
                        }
                    } elseif ($revisions->isEmpty()) {
                        if ($row->revision_requested_at) {
                            $events['changes:'.$row->revision_requested_at] = 'Клиент запросил правки к '.$number.'.';
                            $followups = json_decode($row->change_followups ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                            foreach ($followups as $index => $entry) {
                                $events["changes-followup:$index:".$entry['created_at']] = 'Клиент уточнил правки к '.$number.'.';
                            }
                        }
                        if ($until && $until >= $start && $until <= $end) {
                            $events['expiry:'.$until] = $number.' действует до '.$until.'.';
                        }
                    }

                    if (!$chat) {
                        continue;
                    }
                    foreach ($events as $event => $message) {
                        $sent += (int) $this->send((int) $row->id, $event, $message, $token, (string) $chat);
                    }
                }
            });

        return $sent;
    }

    public static function ownerChats(): array
    {
        $map = json_decode((string) config('miniapp.reminder_chats'), true);
        $chats = [];
        foreach (is_array($map) ? $map : [] as $id => $chat) {
            if (ctype_digit((string) $id) && (is_string($chat) || is_int($chat)) && preg_match('/^-?[0-9]+$/D', (string) $chat)) {
                $chats['user:'.$id] = (string) $chat;
            }
        }
        if ($id = (int) config('miniapp.owner_id')) {
            if ($chat = config('miniapp.reminder_chat_id')) {
                $chats['user:'.$id] ??= (string) $chat;
            }
        }

        return $chats;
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
