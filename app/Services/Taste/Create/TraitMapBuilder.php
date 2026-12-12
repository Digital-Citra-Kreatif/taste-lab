<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

/**
 * Builds the trait map (SPEC §10.2.2): each liked trait cites the reference
 * that exhibits it best, subject to the cap that no reference is cited for
 * more than `maxTraitShare` of traits. Pure service.
 */
final class TraitMapBuilder
{
    /**
     * Maximum number of traits a single reference may be cited for.
     * Uses floor(cap * traitCount), at least 1, so 25% of 8 traits = 2,
     * 25% of 20 traits = 5. (With fewer than 4 traits one citation per
     * reference is allowed so a map can still be built.)
     */
    public static function maxCitations(int $traitCount, float $maxTraitShare): int
    {
        if ($traitCount <= 0) {
            return 0;
        }

        return max(1, (int) floor($maxTraitShare * $traitCount));
    }

    /**
     * Drops weakest liked traits until the trait count fits the citation
     * capacity of the selected references (cap trait count times reference
     * count). With floor-based caps some counts are infeasible as-is
     * (7 traits, cap 1, 6 references = capacity 6); the strongest traits
     * are kept and the rest surface as uncovered in the trait map.
     *
     * @param  list<string>  $traits
     * @param  array<string, float>  $traitWeights  trait => liked weight
     * @return list<string>
     */
    public static function fitWithinCapacity(array $traits, array $traitWeights, int $referenceCount, float $maxTraitShare = 0.25): array
    {
        if ($referenceCount <= 0) {
            return $traits;
        }

        $sorted = $traits;
        usort($sorted, static fn (string $a, string $b): int => ($traitWeights[$b] ?? 0.0) <=> ($traitWeights[$a] ?? 0.0));

        while ($sorted !== [] && count($sorted) > self::maxCitations(count($sorted), $maxTraitShare) * $referenceCount) {
            array_pop($sorted);
        }

        return $sorted;
    }

    /**
     * @param  list<string>  $traits  liked trait keys
     * @param  array<string, array<string, float>>  $scoresByReference  reference id => (trait => score)
     * @param  list<string>  $referenceIds  selected references (order = tie-break)
     * @return array{trait_map: array<string, array{reference_id: string, score: float}>, citations: array<string, int>, violations: list<string>}
     */
    public function build(array $traits, array $scoresByReference, array $referenceIds, float $maxTraitShare = 0.25): array
    {
        $cap = self::maxCitations(count($traits), $maxTraitShare);
        $citations = array_fill_keys($referenceIds, 0);
        $traitMap = [];
        $violations = [];

        // Assign scarce traits first: a trait only one reference exhibits
        // strongly must claim that reference before generalist traits fill
        // its citation cap. Plain input-order greedy can paint itself into
        // a corner and breach the cap even when a feasible map exists.
        $orderedTraits = $this->orderByScarcity($traits, $scoresByReference, $referenceIds);

        foreach ($orderedTraits as $trait) {
            $candidates = [];

            foreach ($referenceIds as $order => $referenceId) {
                $candidates[] = [
                    'id' => $referenceId,
                    'order' => $order,
                    'score' => (float) ($scoresByReference[$referenceId][$trait] ?? 0.0),
                ];
            }

            usort($candidates, static function (array $a, array $b): int {
                $byScore = $b['score'] <=> $a['score'];

                return $byScore !== 0 ? $byScore : $a['order'] <=> $b['order'];
            });

            $chosen = null;

            foreach ($candidates as $candidate) {
                if ($citations[$candidate['id']] < $cap) {
                    $chosen = $candidate;
                    break;
                }
            }

            if ($chosen === null) {
                $chosen = $candidates[0] ?? null;
                $violations[] = sprintf(
                    'Trait [%s] could not be assigned within the %d-citation cap; assigned to [%s] exceeding the cap.',
                    $trait,
                    $cap,
                    $chosen['id'] ?? 'none',
                );
            }

            if ($chosen === null) {
                $violations[] = sprintf('Trait [%s] has no reference to cite.', $trait);

                continue;
            }

            $citations[$chosen['id']]++;
            $traitMap[$trait] = ['reference_id' => $chosen['id'], 'score' => $chosen['score']];

            if ($chosen['score'] <= 0.0) {
                $violations[] = sprintf('Trait [%s] is cited to [%s] with a non-positive score; no selected reference exhibits it.', $trait, $chosen['id']);
            }
        }

        foreach ($citations as $referenceId => $count) {
            if ($count > $cap) {
                $violations[] = sprintf(
                    'Reference [%s] is cited for %d of %d traits (%d%%), exceeding the %.0f%% cap.',
                    $referenceId,
                    $count,
                    count($traits),
                    $traits === [] ? 0 : (int) round($count / count($traits) * 100),
                    $maxTraitShare * 100,
                );
            }
        }

        return ['trait_map' => $traitMap, 'citations' => $citations, 'violations' => $violations];
    }

    /**
     * Orders traits by constrainedness: fewest strongly-exhibiting references
     * first (a reference counts as exhibiting when its score reaches at
     * least half the best score, floored at 0.10), then highest best score,
     * then input order for determinism.
     *
     * @param  list<string>  $traits
     * @param  array<string, array<string, float>>  $scoresByReference
     * @param  list<string>  $referenceIds
     * @return list<string>
     */
    private function orderByScarcity(array $traits, array $scoresByReference, array $referenceIds): array
    {
        $decorated = [];

        foreach ($traits as $index => $trait) {
            $best = null;
            $viable = 0;

            foreach ($referenceIds as $referenceId) {
                $score = (float) ($scoresByReference[$referenceId][$trait] ?? 0.0);
                $best = $best === null ? $score : max($best, $score);
            }

            $threshold = max(0.10, ($best ?? 0.0) * 0.5);

            foreach ($referenceIds as $referenceId) {
                if ((float) ($scoresByReference[$referenceId][$trait] ?? 0.0) >= $threshold) {
                    $viable++;
                }
            }

            $decorated[] = [
                'trait' => $trait,
                'viable' => $viable,
                'best' => $best ?? 0.0,
                'index' => $index,
            ];
        }

        usort($decorated, static function (array $a, array $b): int {
            $byViable = $a['viable'] <=> $b['viable'];

            if ($byViable !== 0) {
                return $byViable;
            }

            $byBest = $b['best'] <=> $a['best'];

            return $byBest !== 0 ? $byBest : $a['index'] <=> $b['index'];
        });

        return array_map(static fn (array $row): string => $row['trait'], $decorated);
    }

    /**
     * @param  array<string, array{reference_id: string, score: float}>  $traitMap
     *
     * @throws ReferenceSetException when any reference exceeds the cap share
     */
    public function assertWithinCap(array $traitMap, int $traitCount, float $maxTraitShare = 0.25): void
    {
        $cap = self::maxCitations($traitCount, $maxTraitShare);
        $citations = [];

        foreach ($traitMap as $entry) {
            $id = $entry['reference_id'];
            $citations[$id] = ($citations[$id] ?? 0) + 1;
        }

        foreach ($citations as $id => $count) {
            if ($count > $cap) {
                throw new ReferenceSetException(sprintf(
                    'Reference [%s] supplies %d of %d traits, exceeding the %.0f%% cap (%d traits).',
                    $id,
                    $count,
                    $traitCount,
                    $maxTraitShare * 100,
                    $cap,
                ));
            }
        }
    }
}
