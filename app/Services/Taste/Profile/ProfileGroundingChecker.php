<?php

declare(strict_types=1);

namespace App\Services\Taste\Profile;

use Illuminate\Support\Facades\Log;
use TasteLab\PreferenceEngine\Export\ProfileData;
use TasteLab\PreferenceEngine\Export\ProfileTrait;

/**
 * Enforces SPEC §9.1 grounding rules on Profile Writer structured outputs:
 * - Every likes/dislikes item's attribute must exist in the exporter's input and match direction
 * - Confidence is copied from the exporter, never trusted from the model
 * - Evidence IDs must be designs from this session with the matching verdict
 * - Failing items are dropped and logged; >20% dropped triggers retry then failover
 */
final class ProfileGroundingChecker
{
    public const float MAX_DROP_RATIO = 0.20;

    /**
     * Evaluate grounding rules without mutating external state.
     *
     * @param  array<string, mixed>  $output
     * @param  array<string, string>  $sessionVerdictByDesignId  design_id => 'like'|'dislike'
     */
    public function evaluate(
        array $output,
        ProfileData $exporter,
        array $sessionVerdictByDesignId,
    ): GroundingEvaluationResult {
        $likesLookup = $this->indexTraits($exporter->likes);
        $dislikesLookup = $this->indexTraits($exporter->dislikes);

        $neutralKeys = [];
        foreach ($exporter->neutral as $neutral) {
            $neutralKeys[$neutral->attribute] = true;
        }

        $unclearKeys = [];
        foreach ($exporter->unclear as $unclear) {
            $unclearKeys[$unclear->attribute] = true;
        }

        $failures = [];

        [$cleanedLikes, $likesChecked, $likesDropped] = $this->filterPolarItems(
            items: is_array($output['likes'] ?? null) ? $output['likes'] : [],
            expectedDirection: 'like',
            exporterLookup: $likesLookup,
            oppositeLookup: $dislikesLookup,
            sessionVerdictByDesignId: $sessionVerdictByDesignId,
            failures: $failures,
        );

        [$cleanedDislikes, $dislikesChecked, $dislikesDropped] = $this->filterPolarItems(
            items: is_array($output['dislikes'] ?? null) ? $output['dislikes'] : [],
            expectedDirection: 'dislike',
            exporterLookup: $dislikesLookup,
            oppositeLookup: $likesLookup,
            sessionVerdictByDesignId: $sessionVerdictByDesignId,
            failures: $failures,
        );

        [$cleanedNeutral, $neutralChecked, $neutralDropped] = $this->filterAttributeNotes(
            items: is_array($output['neutral'] ?? null) ? $output['neutral'] : [],
            section: 'neutral',
            allowedAttributes: $neutralKeys,
            failures: $failures,
        );

        [$cleanedUnclear, $unclearChecked, $unclearDropped] = $this->filterAttributeNotes(
            items: is_array($output['unclear'] ?? null) ? $output['unclear'] : [],
            section: 'unclear',
            allowedAttributes: $unclearKeys,
            failures: $failures,
        );

        $polarChecked = $likesChecked + $dislikesChecked;
        $polarDropped = $likesDropped + $dislikesDropped;
        $allChecked = $polarChecked + $neutralChecked + $unclearChecked;
        $allDropped = $polarDropped + $neutralDropped + $unclearDropped;

        $dropRatio = $polarChecked > 0
            ? ($polarDropped / $polarChecked)
            : ($allChecked > 0 ? ($allDropped / $allChecked) : 0.0);

        $cleaned = $output;
        $cleaned['likes'] = $cleanedLikes;
        $cleaned['dislikes'] = $cleanedDislikes;
        $cleaned['neutral'] = $cleanedNeutral;
        $cleaned['unclear'] = $cleanedUnclear;

        return new GroundingEvaluationResult(
            cleanedOutput: $cleaned,
            checkedPolarCount: $polarChecked,
            droppedPolarCount: $polarDropped,
            checkedAllCount: $allChecked,
            droppedAllCount: $allDropped,
            dropRatio: $dropRatio,
            failures: $failures,
        );
    }

    /**
     * Evaluate grounding and log any dropped items as warnings.
     *
     * @param  array<string, mixed>  $output
     * @param  array<string, string>  $sessionVerdictByDesignId
     */
    public function applyAndLog(
        array $output,
        ProfileData $exporter,
        array $sessionVerdictByDesignId,
        ?string $sessionId = null,
    ): GroundingEvaluationResult {
        $result = $this->evaluate($output, $exporter, $sessionVerdictByDesignId);

        foreach ($result->failures as $failure) {
            Log::warning('Profile writer grounding dropped item.', [
                'session_id' => $sessionId,
                'reason' => $failure,
            ]);
        }

        return $result;
    }

    /**
     * @param  list<ProfileTrait>  $traits
     * @return array{exact: array<string, ProfileTrait>, by_attribute: array<string, list<ProfileTrait>>}
     */
    private function indexTraits(array $traits): array
    {
        $exact = [];
        $byAttribute = [];

        foreach ($traits as $trait) {
            $exact["{$trait->attribute}::{$trait->value}"] = $trait;
            $byAttribute[$trait->attribute][] = $trait;
        }

        return [
            'exact' => $exact,
            'by_attribute' => $byAttribute,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  array{exact: array<string, ProfileTrait>, by_attribute: array<string, list<ProfileTrait>>}  $exporterLookup
     * @param  array{exact: array<string, ProfileTrait>, by_attribute: array<string, list<ProfileTrait>>}  $oppositeLookup
     * @param  array<string, string>  $sessionVerdictByDesignId
     * @param  list<string>  $failures
     * @return array{0: list<array<string, mixed>>, 1: int, 2: int}
     */
    private function filterPolarItems(
        array $items,
        string $expectedDirection,
        array $exporterLookup,
        array $oppositeLookup,
        array $sessionVerdictByDesignId,
        array &$failures,
    ): array {
        $section = $expectedDirection === 'like' ? 'likes' : 'dislikes';
        $cleaned = [];
        $checked = 0;
        $dropped = 0;

        foreach ($items as $index => $item) {
            $checked++;

            if (! is_array($item)) {
                $dropped++;
                $failures[] = "{$section}[{$index}]: item is not an object.";

                continue;
            }

            $attribute = is_string($item['attribute'] ?? null) ? trim($item['attribute']) : '';
            $value = is_string($item['value'] ?? null) ? trim($item['value']) : '';

            if ($attribute === '') {
                $dropped++;
                $failures[] = "{$section}[{$index}]: missing attribute.";

                continue;
            }

            $matchedTrait = $this->matchTrait($attribute, $value, $exporterLookup);
            if ($matchedTrait === null) {
                $dropped++;
                $inOpposite = isset($oppositeLookup['exact']["{$attribute}::{$value}"])
                    || isset($oppositeLookup['by_attribute'][$attribute]);

                $failures[] = $inOpposite
                    ? "{$section}[{$index}] ({$attribute}={$value}): direction mismatch with exporter."
                    : "{$section}[{$index}] ({$attribute}={$value}): attribute/value does not exist in exporter {$section}.";

                continue;
            }

            $rawEvidence = $item['evidence'] ?? [];
            if (! is_array($rawEvidence)) {
                $dropped++;
                $failures[] = "{$section}[{$index}] ({$attribute}={$value}): evidence must be an array.";

                continue;
            }

            $invalidEvidence = [];
            $validEvidence = [];
            foreach ($rawEvidence as $evidenceId) {
                if (! is_string($evidenceId) || trim($evidenceId) === '') {
                    $invalidEvidence[] = (string) $evidenceId;

                    continue;
                }

                $id = trim($evidenceId);
                $verdict = $sessionVerdictByDesignId[$id] ?? null;
                if ($verdict !== $expectedDirection) {
                    $invalidEvidence[] = $id;

                    continue;
                }

                if (! in_array($id, $validEvidence, true)) {
                    $validEvidence[] = $id;
                }
            }

            if ($invalidEvidence !== []) {
                $dropped++;
                $failures[] = sprintf(
                    '%s[%d] (%s=%s): evidence IDs [%s] do not belong to session designs with verdict [%s].',
                    $section,
                    $index,
                    $attribute,
                    $value,
                    implode(', ', $invalidEvidence),
                    $expectedDirection,
                );

                continue;
            }

            $cleaned[] = [
                'attribute' => $matchedTrait->attribute,
                'value' => $matchedTrait->value,
                'strength' => $this->clampStrength($item['strength'] ?? $matchedTrait->strength, $matchedTrait->strength),
                'confidence' => round($matchedTrait->confidence, 4),
                'why' => is_string($item['why'] ?? null) ? trim($item['why']) : '',
                'evidence' => $validEvidence,
            ];
        }

        return [$cleaned, $checked, $dropped];
    }

    /**
     * @param  array{exact: array<string, ProfileTrait>, by_attribute: array<string, list<ProfileTrait>>}  $exporterLookup
     */
    private function matchTrait(string $attribute, string $value, array $exporterLookup): ?ProfileTrait
    {
        $exactKey = "{$attribute}::{$value}";
        if (isset($exporterLookup['exact'][$exactKey])) {
            return $exporterLookup['exact'][$exactKey];
        }

        $candidates = $exporterLookup['by_attribute'][$attribute] ?? [];
        if (count($candidates) === 1) {
            $only = $candidates[0];
            // Scalar attributes (score/tag/measured) export synthetic labels ('high'/'low'/'yes'/'no');
            // allow matching by attribute if direction matches, while keeping choice options strict.
            if (in_array($only->value, ['high', 'low', 'yes', 'no'], true)) {
                return $only;
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  array<string, bool>  $allowedAttributes
     * @param  list<string>  $failures
     * @return array{0: list<array<string, string>>, 1: int, 2: int}
     */
    private function filterAttributeNotes(
        array $items,
        string $section,
        array $allowedAttributes,
        array &$failures,
    ): array {
        $cleaned = [];
        $checked = 0;
        $dropped = 0;

        foreach ($items as $index => $item) {
            $checked++;

            if (! is_array($item)) {
                $dropped++;
                $failures[] = "{$section}[{$index}]: item is not an object.";

                continue;
            }

            $attribute = is_string($item['attribute'] ?? null) ? trim($item['attribute']) : '';
            if ($attribute === '' || ! isset($allowedAttributes[$attribute])) {
                $dropped++;
                $failures[] = "{$section}[{$index}] ({$attribute}): attribute does not exist in exporter {$section}.";

                continue;
            }

            $cleaned[] = [
                'attribute' => $attribute,
                'note' => is_string($item['note'] ?? null) ? trim($item['note']) : '',
            ];
        }

        return [$cleaned, $checked, $dropped];
    }

    private function clampStrength(mixed $value, float $fallback): float
    {
        if (! is_numeric($value)) {
            return round($fallback, 4);
        }

        return round(max(0.0, min(1.0, (float) $value)), 4);
    }
}
