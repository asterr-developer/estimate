<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProposalAccess
{
    public static function owned(Request $request, string $token, bool $lock = false): object
    {
        $query = DB::table('proposals')->where('share_token', $token)->where('owner', self::owner($request));
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        abort_unless($row, 404, 'Предложение не найдено.');
        return $row;
    }

    public static function find(string $token): object
    {
        $proposal = DB::table('proposals')->where('share_token', $token)->first();
        abort_if($proposal === null, 404, 'Предложение не найдено.');

        return $proposal;
    }

    public static function owner(Request $request): string
    {
        if ($request->user()) {
            return 'user:'.$request->user()->id;
        }
        if (!$request->session()->has('proposal_owner')) {
            $request->session()->put('proposal_owner', bin2hex(random_bytes(32)));
        }

        return $request->session()->get('proposal_owner');
    }

    public static function ensureCurrent(object $row, array $snapshot): void
    {
        if (self::replacement($row, $snapshot)) {
            throw ValidationException::withMessages(['proposal' => 'Выпущена новая версия. Откройте актуальное предложение.']);
        }
    }

    public static function replacement(object $row, array $snapshot): ?array
    {
        return ProposalReplacement::find($row, $snapshot['client']);
    }

    public static function snapshot(object $row): array
    {
        $snapshot = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
        unset($snapshot['_offered_variants']);

        return $snapshot;
    }

    public static function isExpired(array $snapshot): bool
    {
        $validUntil = $snapshot['valid_until'] ?? null;

        return $validUntil !== null && $validUntil < today('Europe/Moscow')->toDateString();
    }
}
