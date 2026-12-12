<?php

declare(strict_types=1);

namespace App\Services\Taste\Profile;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Swipe;
use App\Models\Taste\TaxonomyAttribute;
use App\Services\Taste\EffectiveProfileService;
use App\Services\Taste\Evaluation\DesignItem;
use App\Services\Taste\Evaluation\DesignItemLoader;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Evaluation\PosteriorCodec;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Files\Image as AiImage;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Support\ImageFormatConverter;
use TasteLab\PreferenceEngine\Export\NeutralAttribute;
use TasteLab\PreferenceEngine\Export\ProfileData;
use TasteLab\PreferenceEngine\Export\ProfileTrait;
use TasteLab\PreferenceEngine\Export\UnclearAttribute;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Model\PreferenceModel;
use TasteLab\PreferenceEngine\Selection\Clusterer;
use TasteLab\PreferenceEngine\Support\Math;
use Throwable;

/**
 * Assembles the deterministic Profile Writer input payload in PHP (SPEC §9.1):
 * - ProfileExporter output enriched with taxonomy groups, labels, and flags
 * - Up to 8 most-liked designs (super likes first, then highest posterior like)
 *   and 5 most-disliked designs (lowest posterior like), with PNG/JPEG fold thumbnails
 * - All chip counts and comments with verdicts
 * - 2-cluster summary when mixed_taste is flagged
 * - Project brief
 */
final readonly class ProfileWriterInputAssembler
{
    public const int MAX_LIKED_DESIGNS = 8;

    public const int MAX_DISLIKED_DESIGNS = 5;

    public function __construct(
        private EngineSettingsFactory $settingsFactory,
        private FeatureSpaceBuilder $featureSpaces,
        private DesignItemLoader $itemLoader,
        private EffectiveProfileService $effectiveProfiles,
    ) {}

    /**
     * @param  array<array-key, mixed>  $rawOverrides
     * @param  list<string>  $pinnedDesignIds
     * @param  list<string>  $excludedDesignIds
     */
    public function assemble(
        EvaluationSession $session,
        array $rawOverrides = [],
        array $pinnedDesignIds = [],
        array $excludedDesignIds = [],
    ): ProfileWriterInput {
        $project = $session->project()->firstOrFail();

        $space = $this->featureSpaces->build($session->taxonomy_version);
        $settings = $this->settingsFactory->fromSession($session);
        $basePosterior = PosteriorCodec::decode($session->posterior, $space, $settings);

        /** @var Collection<int, Swipe> $swipes */
        $swipes = Swipe::query()
            ->where('session_id', $session->id)
            ->notUndone()
            ->with([
                'design.currentCapture',
                'design.attributes' => static function ($q) use ($session): void {
                    $q->forVersion($session->taxonomy_version);
                },
            ])
            ->orderBy('round')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $likedDesignIds = [];
        $sessionVerdictByDesignId = [];
        /** @var list<Swipe> $likedSwipes */
        $likedSwipes = [];
        /** @var list<Swipe> $dislikedSwipes */
        $dislikedSwipes = [];

        foreach ($swipes as $swipe) {
            if ($swipe->design_id === null || $swipe->design === null) {
                continue;
            }

            if ($swipe->verdict === SwipeVerdict::Like || $swipe->verdict === SwipeVerdict::SuperLike) {
                $likedDesignIds[] = $swipe->design_id;
                $sessionVerdictByDesignId[$swipe->design_id] = 'like';
                $likedSwipes[] = $swipe;
            } elseif ($swipe->verdict === SwipeVerdict::Dislike) {
                $sessionVerdictByDesignId[$swipe->design_id] = 'dislike';
                $dislikedSwipes[] = $swipe;
            }
        }

        $effective = $this->effectiveProfiles->compute(
            posterior: $basePosterior,
            space: $space,
            settings: $settings,
            rawOverrides: $rawOverrides,
            likedDesignIds: $likedDesignIds,
            pinnedDesignIds: $pinnedDesignIds,
            excludedDesignIds: $excludedDesignIds,
        );

        /** @var Collection<string, TaxonomyAttribute> $taxonomyByKey */
        $taxonomyByKey = TaxonomyAttribute::query()
            ->forVersion($session->taxonomy_version)
            ->ordered()
            ->get()
            ->keyBy('key');

        $exporterPayload = $this->buildExporterPayload($effective->profileData, $space, $taxonomyByKey);

        $allSwipedDesignIds = array_values(array_unique(array_merge(
            array_map(static fn (Swipe $s): string => (string) $s->design_id, $likedSwipes),
            array_map(static fn (Swipe $s): string => (string) $s->design_id, $dislikedSwipes),
        )));

        $itemsById = $this->itemLoader->loadByIds($allSwipedDesignIds, $space, $settings, $session->taxonomy_version);
        $model = new PreferenceModel($settings);

        $scoredLikes = $this->rankLikedSwipes($likedSwipes, $itemsById, $model, $effective->effectivePosterior);
        $scoredDislikes = $this->rankDislikedSwipes($dislikedSwipes, $itemsById, $model, $effective->effectivePosterior);

        $topLikedSwipes = array_slice($scoredLikes, 0, self::MAX_LIKED_DESIGNS);
        $topDislikedSwipes = array_slice($scoredDislikes, 0, self::MAX_DISLIKED_DESIGNS);

        $images = [];
        $topLikedDesigns = [];
        foreach ($topLikedSwipes as $entry) {
            $topLikedDesigns[] = $this->formatDesignEntry(
                swipe: $entry['swipe'],
                predictedLike: $entry['predicted_p'],
                taxonomyVersion: $session->taxonomy_version,
                taxonomyByKey: $taxonomyByKey,
                images: $images,
            );
        }

        $topDislikedDesigns = [];
        foreach ($topDislikedSwipes as $entry) {
            $topDislikedDesigns[] = $this->formatDesignEntry(
                swipe: $entry['swipe'],
                predictedLike: $entry['predicted_p'],
                taxonomyVersion: $session->taxonomy_version,
                taxonomyByKey: $taxonomyByKey,
                images: $images,
            );
        }

        $chipsCounts = $this->aggregateChipCounts($swipes);
        $comments = $this->collectComments($swipes);

        $mixedTaste = (bool) (($session->flags['mixed_taste'] ?? null) ?? ($session->convergence['mixed_taste'] ?? false));
        $mixedTasteClusters = $mixedTaste
            ? $this->buildMixedTasteClusters($session, $likedSwipes, $itemsById, $taxonomyByKey)
            : [];

        return new ProfileWriterInput(
            session: $session,
            project: $project,
            effectiveProfile: $effective,
            profileData: $effective->profileData,
            exporterPayload: $exporterPayload,
            topLikedDesigns: $topLikedDesigns,
            topDislikedDesigns: $topDislikedDesigns,
            images: $images,
            chipsCounts: $chipsCounts,
            comments: $comments,
            mixedTaste: $mixedTaste,
            mixedTasteClusters: $mixedTasteClusters,
            sessionVerdictByDesignId: $sessionVerdictByDesignId,
        );
    }

    /**
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     * @return array<string, mixed>
     */
    private function buildExporterPayload(
        ProfileData $profileData,
        FeatureSpace $space,
        Collection $taxonomyByKey,
    ): array {
        $mapTrait = static function (ProfileTrait $trait, string $direction) use ($space, $taxonomyByKey): array {
            $attrModel = $taxonomyByKey->get($trait->attribute);
            $attrDef = $space->attribute($trait->attribute);
            $options = is_array($attrModel?->options) ? $attrModel->options : [];
            $valueLabel = $options[$trait->value] ?? $trait->value;

            return [
                'attribute' => $trait->attribute,
                'label' => $attrModel !== null ? $attrModel->label : $trait->attribute,
                'group' => $attrModel !== null ? $attrModel->group : ($attrDef !== null ? $attrDef->group : 'Other'),
                'kind' => $attrModel !== null ? $attrModel->kind->value : ($attrDef !== null ? $attrDef->kind->value : 'choice'),
                'direction' => $direction,
                'value' => $trait->value,
                'value_label' => $valueLabel,
                'strength' => round($trait->strength, 4),
                'confidence' => round($trait->confidence, 4),
                'mean' => round($trait->mean, 4),
                'variance' => round($trait->variance, 4),
                'settled' => $trait->settled,
            ];
        };

        return [
            'likes' => array_map(
                static fn (ProfileTrait $t): array => $mapTrait($t, 'like'),
                $profileData->likes,
            ),
            'dislikes' => array_map(
                static fn (ProfileTrait $t): array => $mapTrait($t, 'dislike'),
                $profileData->dislikes,
            ),
            'neutral' => array_map(
                static function (NeutralAttribute $n) use ($space, $taxonomyByKey): array {
                    $attrModel = $taxonomyByKey->get($n->attribute);
                    $attrDef = $space->attribute($n->attribute);

                    return [
                        'attribute' => $n->attribute,
                        'label' => $attrModel !== null ? $attrModel->label : $n->attribute,
                        'group' => $attrModel !== null ? $attrModel->group : ($attrDef !== null ? $attrDef->group : 'Other'),
                        'confidence' => round($n->confidence, 4),
                        'status' => 'neutral',
                        'note' => $n->note,
                    ];
                },
                $profileData->neutral,
            ),
            'unclear' => array_map(
                static function (UnclearAttribute $u) use ($space, $taxonomyByKey): array {
                    $attrModel = $taxonomyByKey->get($u->attribute);
                    $attrDef = $space->attribute($u->attribute);

                    return [
                        'attribute' => $u->attribute,
                        'label' => $attrModel !== null ? $attrModel->label : $u->attribute,
                        'group' => $attrModel !== null ? $attrModel->group : ($attrDef !== null ? $attrDef->group : 'Other'),
                        'confidence' => round($u->confidence, 4),
                        'status' => 'unclear',
                        'note' => $u->note,
                    ];
                },
                $profileData->unclear,
            ),
        ];
    }

    /**
     * @param  list<Swipe>  $likedSwipes
     * @param  array<string, DesignItem>  $itemsById
     * @return list<array{swipe: Swipe, predicted_p: float, order: int}>
     */
    private function rankLikedSwipes(
        array $likedSwipes,
        array $itemsById,
        PreferenceModel $model,
        Posterior $posterior,
    ): array {
        $scored = [];

        foreach ($likedSwipes as $idx => $swipe) {
            $item = $itemsById[(string) $swipe->design_id] ?? null;
            $p = $item !== null
                ? $model->predict($posterior, $item->features())->probability
                : ($swipe->predicted_p ?? 0.5);

            $scored[] = [
                'swipe' => $swipe,
                'predicted_p' => $p,
                'order' => $idx,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            $aSuper = $a['swipe']->verdict === SwipeVerdict::SuperLike ? 0 : 1;
            $bSuper = $b['swipe']->verdict === SwipeVerdict::SuperLike ? 0 : 1;

            if ($aSuper !== $bSuper) {
                return $aSuper <=> $bSuper;
            }

            $cmp = $b['predicted_p'] <=> $a['predicted_p'];

            return $cmp !== 0 ? $cmp : ($a['order'] <=> $b['order']);
        });

        return $scored;
    }

    /**
     * @param  list<Swipe>  $dislikedSwipes
     * @param  array<string, DesignItem>  $itemsById
     * @return list<array{swipe: Swipe, predicted_p: float, order: int}>
     */
    private function rankDislikedSwipes(
        array $dislikedSwipes,
        array $itemsById,
        PreferenceModel $model,
        Posterior $posterior,
    ): array {
        $scored = [];

        foreach ($dislikedSwipes as $idx => $swipe) {
            $item = $itemsById[(string) $swipe->design_id] ?? null;
            $p = $item !== null
                ? $model->predict($posterior, $item->features())->probability
                : ($swipe->predicted_p ?? 0.5);

            $scored[] = [
                'swipe' => $swipe,
                'predicted_p' => $p,
                'order' => $idx,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            $cmp = $a['predicted_p'] <=> $b['predicted_p'];

            return $cmp !== 0 ? $cmp : ($a['order'] <=> $b['order']);
        });

        return $scored;
    }

    /**
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     * @param  list<AiImage>  $images
     * @return array<string, mixed>
     */
    private function formatDesignEntry(
        Swipe $swipe,
        float $predictedLike,
        int $taxonomyVersion,
        Collection $taxonomyByKey,
        array &$images,
    ): array {
        /** @var Design $design */
        $design = $swipe->design;
        $tags = $this->extractDesignTags($design, $taxonomyVersion, $taxonomyByKey);

        $imageIndex = null;
        // Ember-only mode is text-only (Meta vision on screenshots times out);
        // the profile is written from tags/descriptions without attachments.
        $aiImage = AiProfile::isEmberOnly()
            ? null
            : $this->loadFoldThumbnailAsPngOrJpeg($design->currentCapture);
        if ($aiImage !== null) {
            $images[] = $aiImage;
            $imageIndex = count($images);
        }

        return [
            'design_id' => $design->id,
            'verdict' => $swipe->verdict->value,
            'predicted_like_p' => round($predictedLike, 4),
            'headline_summary' => $design->headline_summary,
            'description' => $design->description,
            'tags' => $tags,
            'chips' => $swipe->chips ?? [],
            'comment' => $swipe->comment,
            'image_attachment_number' => $imageIndex,
        ];
    }

    /**
     * Load the fold thumbnail as PNG or JPEG (never WebP, converting on the fly via ImageFormatConverter).
     */
    private function loadFoldThumbnailAsPngOrJpeg(?DesignCapture $capture): ?Base64Image
    {
        if ($capture === null) {
            return null;
        }

        $diskName = (string) config('taste.storage.disk', 'taste');
        $disk = Storage::disk($diskName);

        $candidatePaths = array_values(array_filter([
            $capture->thumb_path,
            $capture->fold_path,
        ], static fn (?string $p): bool => is_string($p) && $p !== ''));

        foreach ($candidatePaths as $path) {
            if (! $disk->exists($path)) {
                continue;
            }

            try {
                $bytes = $disk->get($path);
            } catch (Throwable) {
                continue;
            }

            if (! is_string($bytes) || $bytes === '') {
                continue;
            }

            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if (ImageFormatConverter::isWebpBytes($bytes) || $ext === 'webp') {
                try {
                    $jpegBytes = ImageFormatConverter::convertWebpBytes($bytes, 'jpeg', 85);

                    return AiImage::fromBase64(base64_encode($jpegBytes), 'image/jpeg');
                } catch (Throwable $e) {
                    Log::warning('Failed to convert WebP fold thumbnail to JPEG for profile writer.', [
                        'capture_id' => $capture->id,
                        'path' => $path,
                        'error' => $e->getMessage(),
                    ]);

                    continue;
                }
            }

            if ($ext === 'png' || str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
                return AiImage::fromBase64(base64_encode($bytes), 'image/png');
            }

            if (in_array($ext, ['jpg', 'jpeg'], true) || str_starts_with($bytes, "\xFF\xD8\xFF")) {
                return AiImage::fromBase64(base64_encode($bytes), 'image/jpeg');
            }

            try {
                $jpegBytes = ImageFormatConverter::convertWebpBytes($bytes, 'jpeg', 85);

                return AiImage::fromBase64(base64_encode($jpegBytes), 'image/jpeg');
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     * @return array<string, mixed>
     */
    private function extractDesignTags(
        Design $design,
        int $taxonomyVersion,
        Collection $taxonomyByKey,
    ): array {
        $priority = [
            AttributeSource::Manual->value => 3,
            AttributeSource::Measured->value => 2,
            AttributeSource::Ai->value => 1,
        ];

        /** @var array<string, array{score: int, attr: DesignAttribute}> $best */
        $best = [];

        foreach ($design->attributes as $attribute) {
            if ($attribute->taxonomy_version !== $taxonomyVersion) {
                continue;
            }

            $rank = $priority[$attribute->source->value];
            $captureBonus = ($design->current_capture_id !== null && $attribute->capture_id === $design->current_capture_id) ? 2 : 0;
            $score = ($rank * 10) + $captureBonus;

            if (! isset($best[$attribute->attribute_key]) || $score > $best[$attribute->attribute_key]['score']) {
                $best[$attribute->attribute_key] = ['score' => $score, 'attr' => $attribute];
            }
        }

        $tags = [];
        foreach ($best as $key => $entry) {
            $attrRow = $entry['attr'];
            $def = $taxonomyByKey->get($key);
            if ($def === null || ! $def->in_preference_model) {
                continue;
            }

            if ($def->kind === AttributeKind::Tag) {
                $prob = (float) ($attrRow->distribution['yes'] ?? ($attrRow->value === 'yes' ? 1.0 : 0.0));
                if ($prob >= 0.5) {
                    $tags[$key] = $def->label;
                }
            } elseif ($def->kind === AttributeKind::Score) {
                if ($attrRow->value !== null && is_numeric($attrRow->value)) {
                    $tags[$key] = round((float) $attrRow->value, 2);
                }
            } elseif ($def->kind === AttributeKind::Choice) {
                if ($attrRow->value !== null && $attrRow->value !== '') {
                    $tags[$key] = $attrRow->value;
                }
            }
        }

        return $tags;
    }

    /**
     * @param  Collection<int, Swipe>  $swipes
     * @return array{overall: array<string, int>, by_verdict: array<string, array<string, int>>}
     */
    private function aggregateChipCounts(Collection $swipes): array
    {
        $overall = [];
        $byVerdict = [];

        foreach ($swipes as $swipe) {
            $chips = $swipe->chips;
            if (! is_array($chips) || $chips === []) {
                continue;
            }

            $verdict = $swipe->verdict->value;
            foreach ($chips as $chip) {
                $name = trim($chip);
                if ($name === '') {
                    continue;
                }
                $overall[$name] = ($overall[$name] ?? 0) + 1;
                $byVerdict[$verdict][$name] = ($byVerdict[$verdict][$name] ?? 0) + 1;
            }
        }

        arsort($overall);
        foreach ($byVerdict as $verdict => $counts) {
            arsort($counts);
            $byVerdict[$verdict] = $counts;
        }

        return [
            'overall' => $overall,
            'by_verdict' => $byVerdict,
        ];
    }

    /**
     * @param  Collection<int, Swipe>  $swipes
     * @return list<array<string, mixed>>
     */
    private function collectComments(Collection $swipes): array
    {
        $comments = [];

        foreach ($swipes as $swipe) {
            $comment = $swipe->comment !== null ? trim($swipe->comment) : '';
            if ($comment === '') {
                continue;
            }

            $comments[] = [
                'design_id' => $swipe->design_id,
                'verdict' => $swipe->verdict->value,
                'chips' => $swipe->chips ?? [],
                'comment' => $comment,
            ];
        }

        return $comments;
    }

    /**
     * @param  list<Swipe>  $likedSwipes
     * @param  array<string, DesignItem>  $itemsById
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     * @return list<array<string, mixed>>
     */
    private function buildMixedTasteClusters(
        EvaluationSession $session,
        array $likedSwipes,
        array $itemsById,
        Collection $taxonomyByKey,
    ): array {
        $likedItems = [];
        $swipesByDesignId = [];

        foreach ($likedSwipes as $swipe) {
            $designId = (string) $swipe->design_id;
            $item = $itemsById[$designId] ?? null;
            if ($item !== null) {
                $likedItems[] = $item;
                $swipesByDesignId[$designId] = $swipe;
            }
        }

        if (count($likedItems) < 2) {
            return [];
        }

        $rng = Math::deterministicRandomizer(($session->seed ?? 1).':mixed_taste');
        $clustered = Clusterer::cluster($likedItems, 2, $rng);
        $assignments = $clustered['assignments'];

        if ($assignments === []) {
            return [];
        }

        /** @var array<int, list<string>> $groupedIds */
        $groupedIds = [];
        foreach ($assignments as $designId => $clusterIdx) {
            $groupedIds[$clusterIdx][] = $designId;
        }

        $total = count($assignments);
        $clusters = [];

        foreach ($groupedIds as $clusterIdx => $designIds) {
            $tagTally = [];
            foreach ($designIds as $designId) {
                $design = $swipesByDesignId[$designId]->design ?? null;
                if ($design === null) {
                    continue;
                }

                $tags = $this->extractDesignTags($design, $session->taxonomy_version, $taxonomyByKey);
                foreach ($tags as $attrKey => $value) {
                    if (is_string($value)) {
                        $label = "{$attrKey}={$value}";
                        $tagTally[$label] = ($tagTally[$label] ?? 0) + 1;
                    }
                }
            }

            arsort($tagTally);

            $clusters[] = [
                'cluster' => $clusterIdx + 1,
                'share' => round(count($designIds) / max(1, $total), 2),
                'count' => count($designIds),
                'design_ids' => $designIds,
                'top_tags' => array_slice(array_keys($tagTally), 0, 6),
            ];
        }

        usort($clusters, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $clusters;
    }
}
