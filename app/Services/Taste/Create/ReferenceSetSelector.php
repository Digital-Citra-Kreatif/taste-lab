<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

/**
 * Greedy set-cover selection of Create references (SPEC §10.2.1).
 *
 * Pure service: no DB or I/O. Traits are liked features of the confirmed
 * effective profile; each candidate reference carries a trait=>score map
 * (its feature-vector values). Pinned references are forced in, excluded
 * references removed by the caller (and defensively here).
 */
final class ReferenceSetSelector
{
    /**
     * @param  array<string, float>  $traitWeights  trait key => weight (liked features)
     * @param  array<string, array<string, float>>  $candidateScores  reference id => (trait => score)
     * @param  list<string>  $pinnedIds
     * @param  list<string>  $excludedIds
     * @return list<string> selected reference ids (pinned first, then greedy order)
     */
    public function select(
        array $traitWeights,
        array $candidateScores,
        array $pinnedIds = [],
        array $excludedIds = [],
        int $targetCount = 6,
        int $minCount = 4,
        int $maxCount = 8,
        float $coverageThreshold = 0.10,
    ): array {
        if ($traitWeights === []) {
            throw new ReferenceSetException('Create requires at least one liked trait from the effective profile.');
        }

        $excluded = array_flip(array_values(array_filter($excludedIds, static fn (string $id): bool => $id !== '')));
        $pinned = [];

        foreach ($pinnedIds as $pinnedId) {
            if ($pinnedId !== '' && ! isset($excluded[$pinnedId]) && ! in_array($pinnedId, $pinned, true)) {
                $pinned[] = $pinnedId;
            }
        }

        if (count($pinned) > $maxCount) {
            throw new ReferenceSetException(sprintf(
                'Pinned references (%d) exceed the maximum reference count (%d). Unpin some references or raise taste.create.reference_max_count.',
                count($pinned),
                $maxCount,
            ));
        }

        $pool = [];

        foreach ($candidateScores as $id => $scores) {
            if (! isset($excluded[$id])) {
                $pool[$id] = $scores;
            }
        }

        foreach ($pinned as $pinnedId) {
            if (! isset($pool[$pinnedId])) {
                throw new ReferenceSetException(sprintf('Pinned reference [%s] is not in the reference pool.', $pinnedId));
            }
        }

        if (count($pool) < $minCount) {
            throw new ReferenceSetException(sprintf(
                'Create needs at least %d references to synthesize from, but the pool only has %d. Like more designs first.',
                $minCount,
                count($pool),
            ));
        }

        $target = max($minCount, min($targetCount, $maxCount));
        $selected = $pinned;
        $covered = $this->coveredTraits($selected, $pool, $coverageThreshold);

        while (count($selected) < $target) {
            $bestId = null;
            $bestGain = 0.0;

            foreach ($pool as $id => $scores) {
                if (in_array($id, $selected, true)) {
                    continue;
                }

                $gain = 0.0;

                foreach ($traitWeights as $trait => $weight) {
                    if (isset($covered[$trait])) {
                        continue;
                    }

                    $score = (float) ($scores[$trait] ?? 0.0);

                    if ($score >= $coverageThreshold) {
                        $gain += $weight * $score;
                    }
                }

                if ($gain > $bestGain) {
                    $bestGain = $gain;
                    $bestId = $id;
                }
            }

            if ($bestId === null) {
                break;
            }

            $selected[] = $bestId;
            $covered = $this->coveredTraits($selected, $pool, $coverageThreshold);
        }

        // Coverage can saturate before the target/minimum count is reached
        // (a few strong references cover every liked trait). Synthesizing
        // from several references is the point of the set, so pad with the
        // highest-scoring remaining references instead of failing.
        while (count($selected) < $target) {
            $bestId = null;
            $bestScore = null;

            foreach ($pool as $id => $scores) {
                if (in_array($id, $selected, true)) {
                    continue;
                }

                $total = 0.0;

                foreach ($traitWeights as $trait => $weight) {
                    $total += $weight * max(0.0, (float) ($scores[$trait] ?? 0.0));
                }

                if ($bestScore === null || $total > $bestScore) {
                    $bestScore = $total;
                    $bestId = $id;
                }
            }

            if ($bestId === null) {
                break;
            }

            $selected[] = $bestId;
        }

        if (count($selected) < $minCount) {
            throw new ReferenceSetException(sprintf(
                'Greedy set cover found only %d references covering the liked traits; %d are required.',
                count($selected),
                $minCount,
            ));
        }

        return $selected;
    }

    /**
     * Traits covered (score >= threshold) by at least one selected reference.
     *
     * @param  list<string>  $selected
     * @param  array<string, array<string, float>>  $pool
     * @return array<string, true>
     */
    public function coveredTraits(array $selected, array $pool, float $coverageThreshold = 0.10): array
    {
        $covered = [];

        foreach ($selected as $id) {
            foreach (($pool[$id] ?? []) as $trait => $score) {
                if ((float) $score >= $coverageThreshold) {
                    $covered[$trait] = true;
                }
            }
        }

        return $covered;
    }
}
