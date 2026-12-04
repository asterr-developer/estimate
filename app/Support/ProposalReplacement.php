<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class ProposalReplacement
{
    public static function acceptedClientsByParent(string $owner, array $parents): array
    {
        $children = DB::table('proposals')->where('owner', $owner)->whereIn('revision_of', $parents)
            ->whereNotNull('accepted_at')->whereNull('withdrawn_at')->where('snapshot->change_type', 'revision')
            ->get(['revision_of', 'snapshot']);

        return $children->groupBy('revision_of')->map(fn ($revisions) => $revisions->map(
            fn ($revision) => json_decode($revision->snapshot, true, flags: JSON_THROW_ON_ERROR)['client'] ?? null,
        )->all())->all();
    }

    public static function find(object $row, string $client): ?array
    {
        $next = DB::table('proposals')->where('owner', $row->owner)->where('revision_of', $row->id)
            ->whereNull('withdrawn_at')->whereNull('archived_at')
            ->where('snapshot->change_type', 'revision')
            ->where('snapshot->client', $client)
            ->latest('id')->first(['id', 'share_token']);

        return $next ? ['id' => $next->id, 'token' => $next->share_token] : null;
    }
}
