<?php

namespace App\Support;

final class ProjectTotals
{
    /** Versions are ordered from oldest to newest. */
    public static function summarize(iterable $versions): array
    {
        $branches = [];
        $accepted = [];
        $paid = 0;
        $paymentsByBranch = [];
        $kinds = [];

        foreach ($versions as $version) {
            $id = $version['id'];
            $parent = $version['revision_of'];
            $branch = ($version['snapshot']['change_type'] ?? null) === 'additional_work'
                ? $id : ($branches[$parent] ?? $id);
            $branches[$id] = $branch;
            $kinds[$branch] ??= ($version['snapshot']['change_type'] ?? null) === 'additional_work' ? 'additional_work' : 'base';
            if ($version['status'] === 'accepted') {
                $accepted[$branch] = ['id' => $id, 'title' => $version['snapshot']['title'], 'amount' => $version['snapshot']['total']];
            }
            $paid += $version['payment_summary']['paid'];
            $paymentsByBranch[$branch] = ($paymentsByBranch[$branch] ?? 0) + $version['payment_summary']['paid'];
        }

        $agreed = array_sum(array_column($accepted, 'amount'));
        $components = [];
        foreach ($accepted as $branch => $version) {
            $received = $paymentsByBranch[$branch];
            $components[] = $version + ['kind' => $kinds[$branch],
                'paid' => $received, 'remaining' => max(0, $version['amount'] - $received), 'overpaid' => max(0, $received - $version['amount'])];
        }

        return ['agreed' => $agreed, 'paid' => $paid, 'remaining' => array_sum(array_column($components, 'remaining')),
            'overpaid' => array_sum(array_column($components, 'overpaid')), 'unallocated' => $paid - array_sum(array_column($components, 'paid')), 'accepted_count' => count($accepted), 'components' => $components];
    }
}
