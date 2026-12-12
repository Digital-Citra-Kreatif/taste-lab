<?php

declare(strict_types=1);

namespace App\Services\Taste\Evaluation;

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignEmbedding;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureKind;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Feature\FeatureVector;

/**
 * Adapts an Eloquent Design (using its current capture, taxonomy version, manual overrides,
 * and current image embedding) into a preference-engine Item.
 */
final readonly class DesignItem implements Item
{
    private FeatureVector $features;

    /** @var list<float>|null */
    private ?array $embedding;

    private float $qualityScore;

    /**
     * @param  list<float>|null  $precomputedEmbedding
     */
    public function __construct(
        private Design $design,
        FeatureSpace $space,
        Settings $settings,
        int $taxonomyVersion,
        ?string $embeddingModel = null,
        ?FeatureVector $precomputedFeatures = null,
        ?array $precomputedEmbedding = null,
        ?float $precomputedQuality = null,
    ) {
        $this->features = $precomputedFeatures ?? $this->encodeFeatures($design, $space, $settings, $taxonomyVersion);
        $this->embedding = $precomputedFeatures !== null
            ? $precomputedEmbedding
            : $this->extractImageEmbedding(
                $design,
                $embeddingModel ?? (string) config('taste.embeddings.model', 'google/gemini-embedding-2'),
            );
        $this->qualityScore = $precomputedQuality ?? $this->extractQualityScore($design);
    }

    public function id(): string
    {
        return $this->design->id;
    }

    public function features(): FeatureVector
    {
        return $this->features;
    }

    /**
     * @return list<float>|null
     */
    public function embedding(): ?array
    {
        return $this->embedding;
    }

    public function qualityScore(): float
    {
        return $this->qualityScore;
    }

    public function design(): Design
    {
        return $this->design;
    }

    private function encodeFeatures(
        Design $design,
        FeatureSpace $space,
        Settings $settings,
        int $taxonomyVersion,
    ): FeatureVector {
        $byKey = $this->resolveAttributesByKey($design, $taxonomyVersion);
        $captureMeasured = $design->currentCapture !== null ? ($design->currentCapture->measured ?? []) : [];
        $rawValues = [];

        foreach ($space->modelAttributes() as $attrDef) {
            $attrRow = $byKey[$attrDef->key] ?? null;
            $raw = $this->extractRawValue($attrDef, $attrRow, $captureMeasured);
            if ($raw !== null) {
                $rawValues[$attrDef->key] = $raw;
            }
        }

        return $space->encode($rawValues, $settings);
    }

    /**
     * Resolve one winning DesignAttribute per attribute_key for the taxonomy version.
     * Precedence: Manual override > Measured > AI, preferring the design's current capture.
     *
     * @return array<string, DesignAttribute>
     */
    private function resolveAttributesByKey(Design $design, int $taxonomyVersion): array
    {
        $priority = [
            AttributeSource::Manual->value => 3,
            AttributeSource::Measured->value => 2,
            AttributeSource::Ai->value => 1,
        ];

        $currentCaptureId = $design->current_capture_id;
        /** @var array<string, array{score: int, attr: DesignAttribute}> $best */
        $best = [];

        foreach ($design->attributes as $attribute) {
            if ($attribute->taxonomy_version !== $taxonomyVersion) {
                continue;
            }

            $sourceRank = $priority[$attribute->source->value];
            $captureBonus = 0;

            if ($attribute->source === AttributeSource::Manual) {
                // Manual overrides win regardless of capture; prefer current capture or null if multiple exist.
                $captureBonus = ($currentCaptureId !== null && $attribute->capture_id === $currentCaptureId) ? 2 : 1;
            } elseif ($currentCaptureId !== null) {
                if ($attribute->capture_id === $currentCaptureId) {
                    $captureBonus = 2;
                } elseif ($attribute->capture_id === null) {
                    $captureBonus = 1;
                }
            }

            $score = ($sourceRank * 10) + $captureBonus;
            $key = $attribute->attribute_key;

            if (! isset($best[$key]) || $score > $best[$key]['score']) {
                $best[$key] = ['score' => $score, 'attr' => $attribute];
            }
        }

        $resolved = [];
        foreach ($best as $key => $entry) {
            $resolved[$key] = $entry['attr'];
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $captureMeasured
     */
    private function extractRawValue(
        AttributeDefinition $attrDef,
        ?DesignAttribute $attrRow,
        array $captureMeasured,
    ): mixed {
        if ($attrDef->kind === FeatureKind::Measured) {
            if ($attrRow !== null && $attrRow->value !== null && is_numeric($attrRow->value)) {
                return (float) $attrRow->value;
            }

            $rawMeasured = $captureMeasured[$attrDef->key] ?? null;

            return is_numeric($rawMeasured) ? (float) $rawMeasured : null;
        }

        if ($attrRow === null) {
            return null;
        }

        return match ($attrDef->kind) {
            FeatureKind::Choice => $this->extractChoiceRaw($attrRow),
            FeatureKind::Score => $this->extractScoreRaw($attrRow),
            FeatureKind::Tag => $this->extractTagRaw($attrRow),
        };
    }

    private function extractChoiceRaw(DesignAttribute $attrRow): mixed
    {
        if (is_array($attrRow->distribution) && $attrRow->distribution !== []) {
            return $attrRow->distribution;
        }

        return $attrRow->value;
    }

    private function extractScoreRaw(DesignAttribute $attrRow): mixed
    {
        if (is_array($attrRow->distribution) && $attrRow->distribution !== []) {
            return $attrRow->distribution;
        }

        if ($attrRow->value !== null && is_numeric($attrRow->value)) {
            return (float) $attrRow->value;
        }

        return null;
    }

    private function extractTagRaw(DesignAttribute $attrRow): ?float
    {
        if ($attrRow->distribution !== null && isset($attrRow->distribution['yes'])) {
            return (float) $attrRow->distribution['yes'];
        }

        if ($attrRow->value === null) {
            return null;
        }

        if (is_numeric($attrRow->value)) {
            return (float) $attrRow->value;
        }

        return match (strtolower(trim($attrRow->value))) {
            'yes', 'true' => 1.0,
            'no', 'false' => 0.0,
            default => null,
        };
    }

    /**
     * @return list<float>|null
     */
    private function extractImageEmbedding(Design $design, string $embeddingModel): ?array
    {
        $currentCaptureId = $design->current_capture_id;
        /** @var DesignEmbedding|null $fallback */
        $fallback = null;

        foreach ($design->embeddings as $embedding) {
            if ($embedding->kind !== EmbeddingKind::Image || $embedding->model !== $embeddingModel) {
                continue;
            }

            if ($currentCaptureId !== null && $embedding->capture_id === $currentCaptureId) {
                return $embedding->toVector()->toArray();
            }

            $fallback ??= $embedding;
        }

        return $fallback?->toVector()->toArray();
    }

    private function extractQualityScore(Design $design): float
    {
        $quality = $design->quality;

        if (! is_array($quality)) {
            return 0.0;
        }

        $score = $quality['is_high_quality'] ?? null;

        return is_numeric($score) ? (float) $score : 0.0;
    }
}
