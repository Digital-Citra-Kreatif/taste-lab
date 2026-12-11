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

        foreach ($traits as $trait) {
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
