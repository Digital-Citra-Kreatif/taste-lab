<?php

declare(strict_types=1);

namespace App\Services\Taste\Profile;

use App\Models\Taste\Profile;

/**
 * Pure diff engine comparing a candidate Profile version against a confirmed baseline Profile (SPEC §9.3).
 */
final class ProfileDiffService
{
    /**
     * @param  array<string, string>  $attributeLabels
     * @param  array<string, string>  $designLabels
     * @return array<string, mixed>
     */
    public function diff(
        Profile $baseline,
        Profile $candidate,
        array $attributeLabels = [],
        array $designLabels = [],
    ): array {
        $baseColumns = $this->indexColumns($baseline);
        $candColumns = $this->indexColumns($candidate);

        $allKeys = array_values(array_unique(array_merge(
            array_keys($baseColumns),
            array_keys($candColumns),
        )));
        sort($allKeys);

        $traitChanges = [];

        foreach ($allKeys as $key) {
            $before = $baseColumns[$key] ?? null;
            $after = $candColumns[$key] ?? null;

            if ($before === null && $after === null) {
                continue;
            }

            if ($before === null) {
                $traitChanges[] = [
                    'key' => $key,
                    'attribute' => $after['attribute'],
                    'attribute_label' => $attributeLabels[$after['attribute']] ?? $after['attribute'],
                    'value' => $after['value'],
                    'kind' => 'added',
                    'before_column' => null,
                    'after_column' => $after['column'],
                    'before_strength' => null,
                    'after_strength' => $after['strength'],
                ];

                continue;
            }

            if ($after === null) {
                $traitChanges[] = [
                    'key' => $key,
                    'attribute' => $before['attribute'],
                    'attribute_label' => $attributeLabels[$before['attribute']] ?? $before['attribute'],
                    'value' => $before['value'],
                    'kind' => 'removed',
                    'before_column' => $before['column'],
                    'after_column' => null,
                    'before_strength' => $before['strength'],
                    'after_strength' => null,
                ];

                continue;
            }

            $columnChanged = $before['column'] !== $after['column'];
            $strengthChanged = $before['strength'] !== null && $after['strength'] !== null
                && abs($before['strength'] - $after['strength']) >= 0.01;

            if ($columnChanged || $strengthChanged) {
                $traitChanges[] = [
                    'key' => $key,
                    'attribute' => $after['attribute'],
                    'attribute_label' => $attributeLabels[$after['attribute']] ?? $after['attribute'],
                    'value' => $after['value'] ?? $before['value'],
                    'kind' => $columnChanged ? 'moved' : 'strength_changed',
                    'before_column' => $before['column'],
                    'after_column' => $after['column'],
                    'before_strength' => $before['strength'],
                    'after_strength' => $after['strength'],
                ];
            }
        }

        $basePinned = is_array($baseline->pinned_design_ids) ? $baseline->pinned_design_ids : [];
        $candPinned = is_array($candidate->pinned_design_ids) ? $candidate->pinned_design_ids : [];
        $baseExcluded = is_array($baseline->excluded_design_ids) ? $baseline->excluded_design_ids : [];
        $candExcluded = is_array($candidate->excluded_design_ids) ? $candidate->excluded_design_ids : [];

        $mapDesigns = static fn (array $ids): array => array_values(array_map(
            static fn (string $id): array => [
                'id' => $id,
                'label' => $designLabels[$id] ?? $id,
            ],
            $ids,
        ));

        $pinnedAdded = array_values(array_diff($candPinned, $basePinned));
        $pinnedRemoved = array_values(array_diff($basePinned, $candPinned));
        $excludedAdded = array_values(array_diff($candExcluded, $baseExcluded));
        $excludedRemoved = array_values(array_diff($baseExcluded, $candExcluded));

        $baseNarrative = $baseline->narrative_md ?? '';
        $candNarrative = $candidate->narrative_md ?? '';
        $narrativeChanged = trim($baseNarrative) !== trim($candNarrative);

        $baseNotes = $baseline->notes ?? '';
        $candNotes = $candidate->notes ?? '';
        $notesChanged = trim($baseNotes) !== trim($candNotes);

        $weightDeltas = $this->computeWeightDeltas(
            is_array($baseline->effective_weights) ? $baseline->effective_weights : [],
            is_array($candidate->effective_weights) ? $candidate->effective_weights : [],
        );

        $hasChanges = $traitChanges !== []
            || $pinnedAdded !== []
            || $pinnedRemoved !== []
            || $excludedAdded !== []
            || $excludedRemoved !== []
            || $narrativeChanged
            || $notesChanged
            || $weightDeltas !== [];

        return [
            'baseline_id' => $baseline->id,
            'baseline_version' => $baseline->version,
            'candidate_id' => $candidate->id,
            'candidate_version' => $candidate->version,
            'has_changes' => $hasChanges,
            'traits' => $traitChanges,
            'moodboard' => [
                'pinned_added' => $mapDesigns($pinnedAdded),
                'pinned_removed' => $mapDesigns($pinnedRemoved),
                'excluded_added' => $mapDesigns($excludedAdded),
                'excluded_removed' => $mapDesigns($excludedRemoved),
            ],
            'narrative' => [
                'changed' => $narrativeChanged,
                'baseline' => $baseNarrative,
                'candidate' => $candNarrative,
                'lines' => $narrativeChanged ? $this->lineDiff($baseNarrative, $candNarrative) : [],
            ],
            'notes' => [
                'changed' => $notesChanged,
                'baseline' => $baseline->notes,
                'candidate' => $candidate->notes,
            ],
            'weight_deltas' => $weightDeltas,
        ];
    }

    /**
     * @return array<string, array{attribute: string, value: ?string, column: string, strength: ?float}>
     */
    private function indexColumns(Profile $profile): array
    {
        $export = is_array($profile->export) ? $profile->export : [];
        $indexed = [];

        foreach (['likes' => 'like', 'dislikes' => 'dislike'] as $exportKey => $col) {
            foreach ((is_array($export[$exportKey] ?? null) ? $export[$exportKey] : []) as $item) {
                if (! is_array($item) || ! is_string($item['attribute'] ?? null)) {
                    continue;
                }
                $attr = $item['attribute'];
                $val = is_string($item['value'] ?? null) ? $item['value'] : null;
                $key = $val !== null && ! in_array($val, ['high', 'low', 'yes', 'no'], true)
                    ? "{$attr}:{$val}"
                    : $attr;

                $indexed[$key] = [
                    'attribute' => $attr,
                    'value' => $val,
                    'column' => $col,
                    'strength' => is_numeric($item['strength'] ?? null) ? round((float) $item['strength'], 4) : null,
                ];
            }
        }

        foreach (['neutral', 'unclear'] as $col) {
            foreach ((is_array($export[$col] ?? null) ? $export[$col] : []) as $item) {
                if (! is_array($item) || ! is_string($item['attribute'] ?? null)) {
                    continue;
                }
                $attr = $item['attribute'];
                if (isset($indexed[$attr])) {
                    continue;
                }
                $indexed[$attr] = [
                    'attribute' => $attr,
                    'value' => null,
                    'column' => $col,
                    'strength' => null,
                ];
            }
        }

        return $indexed;
    }

    /**
     * @param  array<string, mixed>  $baseWeights
     * @param  array<string, mixed>  $candWeights
     * @return list<array{feature: string, before: float, after: float, delta: float}>
     */
    private function computeWeightDeltas(array $baseWeights, array $candWeights): array
    {
        $features = array_values(array_unique(array_merge(
            array_keys($baseWeights),
            array_keys($candWeights),
        )));

        $deltas = [];
        foreach ($features as $feature) {
            $before = is_numeric($baseWeights[$feature] ?? null) ? (float) $baseWeights[$feature] : 0.0;
            $after = is_numeric($candWeights[$feature] ?? null) ? (float) $candWeights[$feature] : 0.0;
            $diff = $after - $before;

            if (abs($diff) >= 1e-4) {
                $deltas[] = [
                    'feature' => (string) $feature,
                    'before' => round($before, 4),
                    'after' => round($after, 4),
                    'delta' => round($diff, 4),
                ];
            }
        }

        usort($deltas, static fn (array $a, array $b): int => abs($b['delta']) <=> abs($a['delta']));

        return array_slice($deltas, 0, 20);
    }

    /**
     * Compute a readable line-level diff via LCS.
     *
     * @return list<array{type: 'same'|'added'|'removed', text: string}>
     */
    private function lineDiff(string $before, string $after): array
    {
        $a = $before === '' ? [] : (preg_split('/\R/', $before) ?: []);
        $b = $after === '' ? [] : (preg_split('/\R/', $after) ?: []);

        $m = count($a);
        $n = count($b);
        $dp = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));

        for ($i = $m - 1; $i >= 0; $i--) {
            for ($j = $n - 1; $j >= 0; $j--) {
                $dp[$i][$j] = $a[$i] === $b[$j]
                    ? $dp[$i + 1][$j + 1] + 1
                    : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }

        $diff = [];
        $i = 0;
        $j = 0;

        while ($i < $m && $j < $n) {
            if ($a[$i] === $b[$j]) {
                $diff[] = ['type' => 'same', 'text' => $a[$i]];
                $i++;
                $j++;
            } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                $diff[] = ['type' => 'removed', 'text' => $a[$i]];
                $i++;
            } else {
                $diff[] = ['type' => 'added', 'text' => $b[$j]];
                $j++;
            }
        }

        while ($i < $m) {
            $diff[] = ['type' => 'removed', 'text' => $a[$i]];
            $i++;
        }

        while ($j < $n) {
            $diff[] = ['type' => 'added', 'text' => $b[$j]];
            $j++;
        }

        return $diff;
    }
}
