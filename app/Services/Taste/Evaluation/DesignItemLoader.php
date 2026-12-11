<?php

declare(strict_types=1);

namespace App\Services\Taste\Evaluation;

use App\Enums\Taste\EmbeddingKind;
use App\Models\Taste\Design;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;

/**
 * Loads published Designs with the minimal relations needed to adapt them into engine Items.
 */
final class DesignItemLoader
{
    /**
     * Load published designs not in $excludedIds as DesignItem instances.
     *
     * @param  list<string>  $excludedIds
     * @return list<DesignItem>
     */
    public function loadPublishedCandidates(
        FeatureSpace $space,
        Settings $settings,
        int $taxonomyVersion,
        array $excludedIds = [],
    ): array {
        $embeddingModel = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');

        $query = Design::query()
            ->published()
            ->select(['id', 'current_capture_id', 'quality', 'status'])
            ->with([
                'currentCapture:id,measured',
                'attributes' => static function ($q) use ($taxonomyVersion): void {
                    $q->forVersion($taxonomyVersion)
                        ->select(['id', 'design_id', 'capture_id', 'attribute_key', 'taxonomy_version', 'source', 'distribution', 'value']);
                },
                'embeddings' => static function ($q) use ($embeddingModel): void {
                    $q->kind(EmbeddingKind::Image)
                        ->forModel($embeddingModel)
                        ->select(['id', 'design_id', 'capture_id', 'kind', 'model', 'dims', 'vector']);
                },
            ])
            ->orderBy('id');

        if ($excludedIds !== []) {
            $query->whereNotIn('id', $excludedIds);
        }

        $items = [];
        foreach ($query->get() as $design) {
            $items[] = new DesignItem($design, $space, $settings, $taxonomyVersion, $embeddingModel);
        }

        return $items;
    }

    /**
     * Load specific designs by ID keyed by design ID.
     *
     * @param  list<string>  $ids
     * @return array<string, DesignItem>
     */
    public function loadByIds(
        array $ids,
        FeatureSpace $space,
        Settings $settings,
        int $taxonomyVersion,
    ): array {
        if ($ids === []) {
            return [];
        }

        $embeddingModel = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');

        $designs = Design::query()
            ->whereIn('id', $ids)
            ->select(['id', 'current_capture_id', 'quality', 'status'])
            ->with([
                'currentCapture:id,measured',
                'attributes' => static function ($q) use ($taxonomyVersion): void {
                    $q->forVersion($taxonomyVersion)
                        ->select(['id', 'design_id', 'capture_id', 'attribute_key', 'taxonomy_version', 'source', 'distribution', 'value']);
                },
                'embeddings' => static function ($q) use ($embeddingModel): void {
                    $q->kind(EmbeddingKind::Image)
                        ->forModel($embeddingModel)
                        ->select(['id', 'design_id', 'capture_id', 'kind', 'model', 'dims', 'vector']);
                },
            ])
            ->get();

        $items = [];
        foreach ($designs as $design) {
            $items[$design->id] = new DesignItem($design, $space, $settings, $taxonomyVersion, $embeddingModel);
        }

        return $items;
    }

    public function loadOne(
        Design $design,
        FeatureSpace $space,
        Settings $settings,
        int $taxonomyVersion,
    ): DesignItem {
        $embeddingModel = (string) config('taste.embeddings.model', 'google/gemini-embedding-2');

        $design->loadMissing([
            'currentCapture:id,measured',
            'attributes' => static function ($q) use ($taxonomyVersion): void {
                $q->forVersion($taxonomyVersion)
                    ->select(['id', 'design_id', 'capture_id', 'attribute_key', 'taxonomy_version', 'source', 'distribution', 'value']);
            },
            'embeddings' => static function ($q) use ($embeddingModel): void {
                $q->kind(EmbeddingKind::Image)
                    ->forModel($embeddingModel)
                    ->select(['id', 'design_id', 'capture_id', 'kind', 'model', 'dims', 'vector']);
            },
        ]);

        return new DesignItem($design, $space, $settings, $taxonomyVersion, $embeddingModel);
    }
}
