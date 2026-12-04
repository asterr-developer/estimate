<?php

namespace App\Support;

final class ProposalLineDiff
{
    public static function compare(array $before, array $after): array
    {
        $columns = array_flip(['name', 'unit', 'quantity', 'price_cents', 'price', 'optional']);
        $pending = array_map(fn ($line) => array_intersect_key($line, $columns), $after);
        $unmatched = [];
        foreach ($before as $line) {
            $line = array_intersect_key($line, $columns);
            $index = null;
            foreach ($pending as $key => $candidate) {
                if ($candidate == $line) {
                    $index = $key;
                    break;
                }
            }
            if ($index !== null) {
                unset($pending[$index]);
            } else {
                $unmatched[] = $line;
            }
        }

        $diff = [];
        foreach ($unmatched as $line) {
            $index = null;
            foreach ($pending as $key => $candidate) {
                if ($candidate['name'] === $line['name']) {
                    $index = $key;
                    break;
                }
            }
            $diff[] = ['kind' => $index === null ? 'removed' : 'changed', 'before' => $line, 'after' => $pending[$index] ?? null];
            if ($index !== null) {
                unset($pending[$index]);
            }
        }
        foreach ($pending as $line) {
            $diff[] = ['kind' => 'added', 'before' => null, 'after' => $line];
        }

        return $diff;
    }
}
