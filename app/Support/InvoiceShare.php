<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class InvoiceShare
{
    public static function issue(int $invoice): array
    {
        $code = bin2hex(random_bytes(32));
        $now = now();
        $expires = $now->copy()->addDays(30);
        $id = DB::table('proposal_invoice_shares')->insertGetId([
            'invoice_id' => $invoice, 'token_hash' => hash('sha256', $code),
            'created_at' => $now, 'expires_at' => $expires,
        ]);

        return [$id, $code, $expires];
    }

    public static function active(): Builder
    {
        return DB::table('proposal_invoice_shares')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public static function manual(Builder $shares): Builder
    {
        return $shares->whereNotExists(DB::table('invoice_email_attempts')
            ->whereColumn('invoice_email_attempts.share_id', 'proposal_invoice_shares.id')->selectRaw('1'));
    }
}
