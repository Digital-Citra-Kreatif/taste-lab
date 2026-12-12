<?php

declare(strict_types=1);

namespace TasteLab\Admin\Support;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\ProjectStatus;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\Taste\TaxonomyAttribute;
use App\Models\User;
use App\Services\Taste\EffectiveProfileService;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Evaluation\PosteriorCodec;
use App\Services\Taste\Profile\ProfileDiffService;
use App\Support\Taste\IndustryOptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use TasteLab\Admin\Permissions;
use TasteLab\Library\Support\DesignPresenter;

/**
 * Formats Taste Profile versions, columns, evidence, moodboard, and diffs for the Review Board page.
 */
final class ProfilePresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function boardProps(Project $project, ?Profile $selectedProfile, User $user): array
    {
        $industries = IndustryOptions::all();

        $project->loadMissing([
            'owner:id,name,email',
            'activeSession.startFromProfile.project:id,name',
            'confirmedProfile:id,project_id,version,status,confirmed_at',
        ]);

        $profiles = $project->profiles()
            ->with([
                'confirmedByUser:id,name',
                'session:id,status,round,taxonomy_version,concluded_at',
            ])
            ->orderByDesc('version')
            ->get();

        $activeProfile = $selectedProfile ?? $profiles->first();

        $canManage = $user->can('manageEvaluation', $project);
        $canRunCreate = $user->can(Permissions::CREATE_RUN);
        $swipeUrl = route('sunrice.admin.taste.projects.swipe', $project);

        $versions = $profiles->map(static function (Profile $item): array {
            return [
                'id' => $item->id,
                'version' => $item->version,
                'status' => $item->status->value,
                'session_id' => $item->session_id,
                'narrative_edited' => $item->narrative_edited,
                'overrides_count' => is_array($item->overrides) ? count($item->overrides) : 0,
                'pinned_count' => is_array($item->pinned_design_ids) ? count($item->pinned_design_ids) : 0,
                'excluded_count' => is_array($item->excluded_design_ids) ? count($item->excluded_design_ids) : 0,
                'confirmed_at' => $item->confirmed_at?->toIso8601String(),
                'confirmed_by' => $item->confirmedByUser !== null ? [
                    'id' => $item->confirmedByUser->id,
                    'name' => $item->confirmedByUser->name,
                ] : null,
                'created_at' => $item->created_at?->toIso8601String(),
            ];
        })->values()->all();

        if ($activeProfile === null) {
            return [
                'project' => ProjectPresenter::formatProject($project, $industries),
                'canManage' => $canManage,
                'canRunCreate' => $canRunCreate,
                'versions' => $versions,
                'profile' => null,
                'diffAgainstConfirmed' => null,
                'confirmedProfileVersion' => $project->confirmedProfile?->version,
                'swipeUrl' => $swipeUrl,
                'activeSessionStatus' => $project->activeSession?->status->value,
            ];
        }

        $activeProfile->loadMissing(['confirmedByUser:id,name']);
        $session = $activeProfile->session()->firstOrFail();
        $taxonomyVersion = $session->taxonomy_version;

        /** @var Collection<string, TaxonomyAttribute> $taxonomyByKey */
        $taxonomyByKey = TaxonomyAttribute::query()
            ->forVersion($taxonomyVersion)
            ->ordered()
            ->get()
            ->keyBy('key');

        $attributeLabels = [];
        foreach ($taxonomyByKey as $key => $attr) {
            $attributeLabels[$key] = $attr->label;
        }

        /** @var Collection<int, Swipe> $swipes */
        $swipes = Swipe::query()
            ->where('session_id', $session->id)
            ->notUndone()
            ->whereNotNull('design_id')
            ->with([
                'design.currentCapture',
                'design.attributes' => static function ($q) use ($taxonomyVersion): void {
                    $q->forVersion($taxonomyVersion);
                },
            ])
            ->orderBy('round')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $swipesByDesignId = [];
        $designLabels = [];
        foreach ($swipes as $swipe) {
            if ($swipe->design !== null) {
                $swipesByDesignId[$swipe->design->id] = $swipe;
                $designLabels[$swipe->design->id] = self::designDisplayName($swipe->design);
            }
        }

        $pinnedIds = array_values(array_filter(
            is_array($activeProfile->pinned_design_ids) ? $activeProfile->pinned_design_ids : [],
            'is_string',
        ));
        $excludedIds = array_values(array_filter(
            is_array($activeProfile->excluded_design_ids) ? $activeProfile->excluded_design_ids : [],
            'is_string',
        ));

        $missingExtraIds = array_values(array_diff(
            array_unique(array_merge($pinnedIds, $excludedIds)),
            array_keys($swipesByDesignId),
        ));

        $extraDesignsById = $missingExtraIds !== []
            ? Design::query()
                ->whereIn('id', $missingExtraIds)
                ->with('currentCapture')
                ->get()
                ->keyBy('id')
            : collect();

        foreach ($extraDesignsById as $extraDesign) {
            $designLabels[$extraDesign->id] = self::designDisplayName($extraDesign);
        }

        $export = self::resolveExport($activeProfile, $session);
        $effectivePosterior = is_array($export['effective_posterior'] ?? null)
            ? $export['effective_posterior']
            : (is_array($session->posterior) ? $session->posterior : []);

        $posteriorMeans = self::indexPosteriorMeans($effectivePosterior);
        $settledThreshold = (float) config('taste.evaluation.settled_confidence', 0.85);
        $strengthSaturation = max(1e-6, (float) config('taste.evaluation.strength_saturation', 2.0));
        $overrides = is_array($activeProfile->overrides) ? $activeProfile->overrides : [];
        $writerOutput = is_array($activeProfile->writer_output) ? $activeProfile->writer_output : [];

        $writerPolarByKey = self::indexWriterPolar($writerOutput);
        $writerNeutralByAttr = self::indexWriterNotes($writerOutput['neutral'] ?? []);
        $writerUnclearByAttr = self::indexWriterNotes($writerOutput['unclear'] ?? []);

        $claimReviews = is_array($activeProfile->claim_reviews) ? $activeProfile->claim_reviews : [];

        $likeChips = self::formatPolarChips(
            traits: is_array($export['likes'] ?? null) ? $export['likes'] : [],
            direction: 'like',
            taxonomyByKey: $taxonomyByKey,
            overrides: $overrides,
            writerPolarByKey: $writerPolarByKey,
            swipes: $swipes,
            swipesByDesignId: $swipesByDesignId,
            taxonomyVersion: $taxonomyVersion,
            settledThreshold: $settledThreshold,
            strengthSaturation: $strengthSaturation,
            claimReviews: $claimReviews,
        );

        $dislikeChips = self::formatPolarChips(
            traits: is_array($export['dislikes'] ?? null) ? $export['dislikes'] : [],
            direction: 'dislike',
            taxonomyByKey: $taxonomyByKey,
            overrides: $overrides,
            writerPolarByKey: $writerPolarByKey,
            swipes: $swipes,
            swipesByDesignId: $swipesByDesignId,
            taxonomyVersion: $taxonomyVersion,
            settledThreshold: $settledThreshold,
            strengthSaturation: $strengthSaturation,
            claimReviews: $claimReviews,
        );

        $neutralChips = self::formatNeutralChips(
            neutralEntries: is_array($export['neutral'] ?? null) ? $export['neutral'] : [],
            taxonomyByKey: $taxonomyByKey,
            overrides: $overrides,
            writerNeutralByAttr: $writerNeutralByAttr,
            posteriorMeans: $posteriorMeans,
            settledThreshold: $settledThreshold,
        );

        $unclearItems = self::formatUnclearItems(
            unclearEntries: is_array($export['unclear'] ?? null) ? $export['unclear'] : [],
            taxonomyByKey: $taxonomyByKey,
            writerUnclearByAttr: $writerUnclearByAttr,
            posteriorMeans: $posteriorMeans,
        );

        $moodboard = self::buildMoodboard(
            swipes: $swipes,
            extraDesignsById: $extraDesignsById,
            pinnedIds: $pinnedIds,
            excludedIds: $excludedIds,
        );

        $confirmedProfile = $profiles->first(
            static fn (Profile $p): bool => $p->status === ProfileStatus::Confirmed,
        );

        $diffAgainstConfirmed = null;
        if ($confirmedProfile !== null && $confirmedProfile->id !== $activeProfile->id) {
            $diffAgainstConfirmed = app(ProfileDiffService::class)->diff(
                baseline: $confirmedProfile,
                candidate: $activeProfile,
                attributeLabels: $attributeLabels,
                designLabels: $designLabels,
            );
        }

        $previousProfile = $profiles->first(
            static fn (Profile $p): bool => $p->version === $activeProfile->version - 1,
        );
        $diffAgainstPrevious = null;
        if ($previousProfile !== null) {
            $diffAgainstPrevious = app(ProfileDiffService::class)->diff(
                baseline: $previousProfile,
                candidate: $activeProfile,
                attributeLabels: $attributeLabels,
                designLabels: $designLabels,
            );
        }

        $canRefine = $project->status !== ProjectStatus::Done
            && $project->active_session_id === $session->id
            && $session->status !== SessionStatus::Archived;

        return [
            'project' => ProjectPresenter::formatProject($project, $industries),
            'canManage' => $canManage,
            'canRunCreate' => $canRunCreate,
            'versions' => $versions,
            'confirmedProfileVersion' => $confirmedProfile?->version,
            'swipeUrl' => $swipeUrl,
            'activeSessionStatus' => $project->activeSession?->status->value,
            'diffAgainstConfirmed' => $diffAgainstConfirmed,
            'diffAgainstPrevious' => $diffAgainstPrevious,
            'profile' => [
                'id' => $activeProfile->id,
                'version' => $activeProfile->version,
                'status' => $activeProfile->status->value,
                'session_id' => $activeProfile->session_id,
                'session_status' => $session->status->value,
                'can_refine' => $canRefine,
                'narrative_md' => $activeProfile->narrative_md ?? '',
                'narrative_edited' => $activeProfile->narrative_edited,
                'notes' => $activeProfile->notes ?? '',
                'confirmed_at' => $activeProfile->confirmed_at?->toIso8601String(),
                'confirmed_by' => $activeProfile->confirmedByUser !== null ? [
                    'id' => $activeProfile->confirmedByUser->id,
                    'name' => $activeProfile->confirmedByUser->name,
                ] : null,
                'created_at' => $activeProfile->created_at?->toIso8601String(),
                'writer_output' => [
                    'summary' => is_string($writerOutput['summary'] ?? null) ? $writerOutput['summary'] : '',
                    'directions' => is_array($writerOutput['directions'] ?? null) ? array_values($writerOutput['directions']) : [],
                    'tensions' => is_array($writerOutput['tensions'] ?? null) ? array_values($writerOutput['tensions']) : [],
                    'tokens_direction' => is_array($writerOutput['tokens_direction'] ?? null) ? $writerOutput['tokens_direction'] : null,
                    'do' => is_array($writerOutput['do'] ?? null) ? array_values($writerOutput['do']) : [],
                    'dont' => is_array($writerOutput['dont'] ?? null) ? array_values($writerOutput['dont']) : [],
                ],
                'columns' => [
                    'like' => $likeChips,
                    'neutral' => $neutralChips,
                    'dislike' => $dislikeChips,
                ],
                'evidence_revision' => $activeProfile->evidence_revision,
                'session_evidence_revision' => (int) ($session->evidence_revision ?? 0),
                'draft_stale' => $activeProfile->draft_stale
                    || ($activeProfile->evidence_revision !== null && (int) ($session->evidence_revision ?? 0) !== $activeProfile->evidence_revision),
                'comment_interpretations' => self::formatCommentInterpretations($swipes),
                'unclear' => $unclearItems,
                'moodboard' => $moodboard,
                'overrides_count' => count($overrides),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveExport(Profile $profile, EvaluationSession $session): array
    {
        if (is_array($profile->export) && isset($profile->export['likes'], $profile->export['dislikes'])) {
            return $profile->export;
        }

        $spaceBuilder = app(FeatureSpaceBuilder::class);
        if (! $spaceBuilder->hasModelAttributes($session->taxonomy_version)) {
            return ['likes' => [], 'dislikes' => [], 'neutral' => [], 'unclear' => []];
        }

        $space = $spaceBuilder->build($session->taxonomy_version);
        $settings = app(EngineSettingsFactory::class)->fromSession($session);
        $posterior = PosteriorCodec::decode($session->posterior, $space, $settings);

        return app(EffectiveProfileService::class)->compute(
            posterior: $posterior,
            space: $space,
            settings: $settings,
            rawOverrides: is_array($profile->overrides) ? $profile->overrides : [],
        )->profileData->toArray();
    }

    /**
     * @param  array<string, mixed>  $posteriorPayload
     * @return array<string, float>
     */
    private static function indexPosteriorMeans(array $posteriorPayload): array
    {
        $names = is_array($posteriorPayload['feature_names'] ?? null) ? $posteriorPayload['feature_names'] : [];
        $means = is_array($posteriorPayload['means'] ?? null) ? $posteriorPayload['means'] : [];
        $indexed = [];

        foreach ($names as $idx => $name) {
            if (is_string($name) && isset($means[$idx]) && is_numeric($means[$idx])) {
                $indexed[$name] = (float) $means[$idx];
            }
        }

        return $indexed;
    }

    /**
     * @param  array<string, mixed>  $writerOutput
     * @return array<string, array{why: string, evidence: list<string>}>
     */
    private static function indexWriterPolar(array $writerOutput): array
    {
        $indexed = [];

        foreach (['likes' => 'like', 'dislikes' => 'dislike'] as $key => $dir) {
            foreach ((is_array($writerOutput[$key] ?? null) ? $writerOutput[$key] : []) as $item) {
                if (! is_array($item) || ! is_string($item['attribute'] ?? null)) {
                    continue;
                }

                $attr = $item['attribute'];
                $val = is_string($item['value'] ?? null) ? $item['value'] : '';
                $evidence = is_array($item['evidence'] ?? null)
                    ? array_values(array_filter($item['evidence'], 'is_string'))
                    : [];
                $why = is_string($item['why'] ?? null) ? $item['why'] : '';

                $entry = ['why' => $why, 'evidence' => $evidence];
                $indexed["{$dir}::{$attr}::{$val}"] = $entry;
                $indexed["{$dir}::{$attr}"] ??= $entry;
            }
        }

        return $indexed;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<string, string>
     */
    private static function indexWriterNotes(array $items): array
    {
        $notes = [];
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['attribute'] ?? null) && is_string($item['note'] ?? null)) {
                $notes[$item['attribute']] = $item['note'];
            }
        }

        return $notes;
    }

    /**
     * @param  array<array-key, mixed>  $traits
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     * @param  array<string, mixed>  $overrides
     * @param  array<string, array{why: string, evidence: list<string>}>  $writerPolarByKey
     * @param  Collection<int, Swipe>  $swipes
     * @param  array<string, Swipe>  $swipesByDesignId
     * @param  array<string, mixed>  $claimReviews
     * @return list<array<string, mixed>>
     */
    private static function formatPolarChips(
        array $traits,
        string $direction,
        Collection $taxonomyByKey,
        array $overrides,
        array $writerPolarByKey,
        Collection $swipes,
        array $swipesByDesignId,
        int $taxonomyVersion,
        float $settledThreshold,
        float $strengthSaturation,
        array $claimReviews = [],
    ): array {
        $chips = [];

        foreach ($traits as $trait) {
            if (! is_array($trait) || ! is_string($trait['attribute'] ?? null)) {
                continue;
            }

            $attrKey = $trait['attribute'];
            $value = is_string($trait['value'] ?? null) ? $trait['value'] : '';
            $attrDef = $taxonomyByKey->get($attrKey);
            $isChoice = $attrDef !== null && $attrDef->kind === AttributeKind::Choice;
            $feature = $isChoice ? "{$attrKey}:{$value}" : $attrKey;

            $override = is_array($overrides[$feature] ?? null) ? $overrides[$feature] : null;
            $writerEntry = $writerPolarByKey["{$direction}::{$attrKey}::{$value}"]
                ?? $writerPolarByKey["{$direction}::{$attrKey}"]
                ?? null;

            $mean = is_numeric($trait['mean'] ?? null) ? (float) $trait['mean'] : 0.0;
            $variance = is_numeric($trait['variance'] ?? null) ? (float) $trait['variance'] : 1.0;
            $strength = is_numeric($trait['strength'] ?? null) ? (float) $trait['strength'] : 0.0;
            $confidence = is_numeric($trait['confidence'] ?? null) ? (float) $trait['confidence'] : 0.5;
            $settled = (bool) ($trait['settled'] ?? ($confidence >= $settledThreshold));
            $weight = is_array($override) && is_numeric($override['strength'] ?? null)
                ? (float) $override['strength']
                : round(max(0.2, min($strengthSaturation, abs($mean) > 0 ? abs($mean) : ($strength * $strengthSaturation))), 2);

            $evidenceDesigns = self::resolveChipEvidence(
                attrKey: $attrKey,
                value: $value,
                attrDef: $attrDef,
                direction: $direction,
                writerCitedIds: $writerEntry['evidence'] ?? [],
                swipes: $swipes,
                swipesByDesignId: $swipesByDesignId,
                taxonomyVersion: $taxonomyVersion,
            );

            $contradicting = self::resolveChipEvidence(
                attrKey: $attrKey,
                value: $value,
                attrDef: $attrDef,
                direction: $direction === 'like' ? 'dislike' : 'like',
                writerCitedIds: [],
                swipes: $swipes,
                swipesByDesignId: $swipesByDesignId,
                taxonomyVersion: $taxonomyVersion,
            );
            $claimReview = is_array($claimReviews[$feature] ?? null) ? ($claimReviews[$feature]['review'] ?? null) : null;

            $chips[] = [
                'id' => $feature,
                'feature' => $feature,
                'attribute' => $attrKey,
                'attribute_label' => $attrDef->label ?? Str::headline($attrKey),
                'group' => $attrDef->group ?? 'Other',
                'kind' => $attrDef->kind->value ?? 'choice',
                'value' => $value,
                'value_label' => self::formatValueLabel($attrDef, $value),
                'direction' => $direction,
                'strength' => round($strength, 4),
                'weight' => round($weight, 2),
                'mean' => round($mean, 4),
                'variance' => round($variance, 4),
                'confidence' => round($confidence, 4),
                'settled' => $settled || $override !== null,
                'overridden' => $override !== null,
                'override_direction' => is_string($override['direction'] ?? null) ? $override['direction'] : null,
                'claim_review' => is_string($claimReview) ? $claimReview : null,
                'supporting_design' => $evidenceDesigns[0] ?? null,
                'contradicting_design' => $contradicting[0] ?? null,
                'why' => $writerEntry['why'] ?? null,
                'evidence_designs' => $evidenceDesigns,
                'options' => self::attributeOptions($attrDef, []),
            ];
        }

        return $chips;
    }

    /**
     * @param  array<array-key, mixed>  $neutralEntries
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     * @param  array<string, mixed>  $overrides
     * @param  array<string, string>  $writerNeutralByAttr
     * @param  array<string, float>  $posteriorMeans
     * @return list<array<string, mixed>>
     */
    private static function formatNeutralChips(
        array $neutralEntries,
        Collection $taxonomyByKey,
        array $overrides,
        array $writerNeutralByAttr,
        array $posteriorMeans,
        float $settledThreshold,
    ): array {
        $chips = [];
        $representedFeatures = [];

        foreach ($neutralEntries as $entry) {
            if (! is_array($entry) || ! is_string($entry['attribute'] ?? null)) {
                continue;
            }

            $attrKey = $entry['attribute'];
            $attrDef = $taxonomyByKey->get($attrKey);
            $options = self::attributeOptions($attrDef, $posteriorMeans);
            $defaultFeature = $attrDef !== null && $attrDef->kind === AttributeKind::Choice && $options !== []
                ? $options[0]['feature']
                : $attrKey;

            $override = is_array($overrides[$attrKey] ?? null) ? $overrides[$attrKey] : null;
            $confidence = is_numeric($entry['confidence'] ?? null) ? (float) $entry['confidence'] : 0.7;

            $representedFeatures[$attrKey] = true;
            foreach ($options as $opt) {
                $representedFeatures[$opt['feature']] = true;
            }

            $chips[] = [
                'id' => $attrKey,
                'feature' => $defaultFeature,
                'attribute' => $attrKey,
                'attribute_label' => $attrDef->label ?? Str::headline($attrKey),
                'group' => $attrDef->group ?? 'Other',
                'kind' => $attrDef->kind->value ?? 'score',
                'value' => '',
                'value_label' => 'Neutral',
                'direction' => 'neutral',
                'strength' => 0.0,
                'weight' => 1.0,
                'mean' => 0.0,
                'variance' => 0.05,
                'confidence' => round($confidence, 4),
                'settled' => $override !== null || $confidence >= $settledThreshold,
                'overridden' => $override !== null,
                'override_direction' => is_string($override['direction'] ?? null) ? $override['direction'] : null,
                'why' => $writerNeutralByAttr[$attrKey] ?? (is_string($entry['note'] ?? null) ? $entry['note'] : null),
                'evidence_designs' => [],
                'options' => $options,
            ];
        }

        // Also surface specific choice options explicitly moved to Neutral so they remain visible in the Neutral column.
        foreach ($overrides as $feature => $override) {
            if (! is_array($override) || ($override['direction'] ?? null) !== 'neutral') {
                continue;
            }
            if (isset($representedFeatures[$feature])) {
                continue;
            }

            $attrKey = is_string($override['attribute'] ?? null) ? $override['attribute'] : (string) $feature;
            $value = is_string($override['value'] ?? null) ? $override['value'] : '';
            $attrDef = $taxonomyByKey->get($attrKey);

            $chips[] = [
                'id' => (string) $feature,
                'feature' => (string) $feature,
                'attribute' => $attrKey,
                'attribute_label' => $attrDef->label ?? Str::headline($attrKey),
                'group' => $attrDef->group ?? 'Other',
                'kind' => $attrDef->kind->value ?? 'choice',
                'value' => $value,
                'value_label' => $value !== '' ? self::formatValueLabel($attrDef, $value) : 'Neutral',
                'direction' => 'neutral',
                'strength' => 0.0,
                'weight' => 1.0,
                'mean' => 0.0,
                'variance' => 0.05,
                'confidence' => 1.0,
                'settled' => true,
                'overridden' => true,
                'override_direction' => 'neutral',
                'why' => 'Moved to neutral by reviewer.',
                'evidence_designs' => [],
                'options' => self::attributeOptions($attrDef, $posteriorMeans),
            ];
        }

        return $chips;
    }

    /**
     * @param  array<array-key, mixed>  $unclearEntries
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     * @param  array<string, string>  $writerUnclearByAttr
     * @param  array<string, float>  $posteriorMeans
     * @return list<array<string, mixed>>
     */
    private static function formatUnclearItems(
        array $unclearEntries,
        Collection $taxonomyByKey,
        array $writerUnclearByAttr,
        array $posteriorMeans,
    ): array {
        $items = [];

        foreach ($unclearEntries as $entry) {
            if (! is_array($entry) || ! is_string($entry['attribute'] ?? null)) {
                continue;
            }

            $attrKey = $entry['attribute'];
            $attrDef = $taxonomyByKey->get($attrKey);
            $options = self::attributeOptions($attrDef, $posteriorMeans);
            $defaultFeature = $attrDef !== null && $attrDef->kind === AttributeKind::Choice && $options !== []
                ? $options[0]['feature']
                : $attrKey;

            $items[] = [
                'attribute' => $attrKey,
                'attribute_label' => $attrDef->label ?? Str::headline($attrKey),
                'group' => $attrDef->group ?? 'Other',
                'kind' => $attrDef->kind->value ?? 'score',
                'core' => $attrDef->core ?? false,
                'confidence' => is_numeric($entry['confidence'] ?? null) ? round((float) $entry['confidence'], 4) : 0.5,
                'note' => $writerUnclearByAttr[$attrKey] ?? (is_string($entry['note'] ?? null) ? $entry['note'] : 'Mixed or insufficient signal.'),
                'feature' => $defaultFeature,
                'options' => $options,
            ];
        }

        return $items;
    }

    /**
     * @param  list<string>  $writerCitedIds
     * @param  Collection<int, Swipe>  $swipes
     * @param  array<string, Swipe>  $swipesByDesignId
     * @return list<array<string, mixed>>
     */
    private static function resolveChipEvidence(
        string $attrKey,
        string $value,
        ?TaxonomyAttribute $attrDef,
        string $direction,
        array $writerCitedIds,
        Collection $swipes,
        array $swipesByDesignId,
        int $taxonomyVersion,
    ): array {
        $matchesDirection = static function (Swipe $swipe) use ($direction): bool {
            return $direction === 'like'
                ? in_array($swipe->verdict, [SwipeVerdict::Like, SwipeVerdict::SuperLike], true)
                : $swipe->verdict === SwipeVerdict::Dislike;
        };

        $evidence = [];
        $seen = [];

        foreach ($writerCitedIds as $designId) {
            $swipe = $swipesByDesignId[$designId] ?? null;
            if ($swipe === null || $swipe->design === null || ! $matchesDirection($swipe)) {
                continue;
            }

            $evidence[] = self::formatEvidenceCard($swipe, writerCited: true);
            $seen[$designId] = true;
        }

        // Fill remaining evidence slots with matching swipes whose design exhibits this trait.
        foreach ($swipes as $swipe) {
            if (count($evidence) >= 8) {
                break;
            }

            $design = $swipe->design;
            if ($design === null || isset($seen[$design->id]) || ! $matchesDirection($swipe)) {
                continue;
            }

            if (self::designExhibitsTrait($design, $attrKey, $value, $attrDef, $taxonomyVersion)) {
                $evidence[] = self::formatEvidenceCard($swipe, writerCited: false);
                $seen[$design->id] = true;
            }
        }

        return $evidence;
    }

    private static function designExhibitsTrait(
        Design $design,
        string $attrKey,
        string $value,
        ?TaxonomyAttribute $attrDef,
        int $taxonomyVersion,
    ): bool {
        $winning = self::winningAttributeForDesign($design, $attrKey, $taxonomyVersion);
        if ($winning === null) {
            return false;
        }

        if ($attrDef === null || $attrDef->kind === AttributeKind::Choice) {
            return $winning->value === $value;
        }

        if ($attrDef->kind === AttributeKind::Tag) {
            $prob = (float) ($winning->distribution['yes'] ?? ($winning->value === 'yes' ? 1.0 : 0.0));

            return $value === 'yes' ? $prob >= 0.5 : $prob < 0.5;
        }

        if ($attrDef->kind === AttributeKind::Score && is_numeric($winning->value)) {
            $score = (float) $winning->value;

            return $value === 'high' ? $score >= 3.0 : $score <= 3.0;
        }

        return true;
    }

    private static function winningAttributeForDesign(Design $design, string $attrKey, int $taxonomyVersion): ?DesignAttribute
    {
        $priority = [
            AttributeSource::Manual->value => 3,
            AttributeSource::Measured->value => 2,
            AttributeSource::Ai->value => 1,
        ];

        $bestScore = -1;
        $best = null;

        foreach ($design->attributes as $attribute) {
            if ($attribute->taxonomy_version !== $taxonomyVersion || $attribute->attribute_key !== $attrKey) {
                continue;
            }

            $rank = $priority[$attribute->source->value];
            $captureBonus = ($design->current_capture_id !== null && $attribute->capture_id === $design->current_capture_id) ? 2 : 0;
            $score = ($rank * 10) + $captureBonus;

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $attribute;
            }
        }

        return $best;
    }

    /**
     * How Jev read each parsed comment, so the reviewer can correct it.
     *
     * @param  Collection<int, Swipe>  $swipes
     * @return list<array<string, mixed>>
     */
    private static function formatCommentInterpretations(Collection $swipes): array
    {
        $interpretations = [];

        foreach ($swipes as $swipe) {
            $signals = is_array($swipe->parsed_signals) ? $swipe->parsed_signals : null;
            if ($signals === null || $swipe->comment === null || trim($swipe->comment) === '') {
                continue;
            }

            $groups = [];
            $groupSignals = is_array($signals['groups'] ?? null) ? $signals['groups'] : [];
            foreach ($groupSignals as $groupName => $entry) {
                if (! is_string($groupName) || ! is_array($entry)) {
                    continue;
                }
                $choice = is_string($entry['choice'] ?? null) ? $entry['choice'] : null;
                $applied = $entry['applied_direction'] ?? null;
                if ($choice === 'not_mentioned' && $applied === null) {
                    continue;
                }
                $groups[] = [
                    'group' => $groupName,
                    'choice' => $choice,
                    'applied_direction' => is_string($applied) ? $applied : null,
                    'probabilities' => is_array($entry['probabilities'] ?? null) ? $entry['probabilities'] : [],
                    'corrected' => isset($entry['corrected_by']),
                ];
            }

            if ($groups === []) {
                continue;
            }

            $interpretations[] = [
                'swipe_id' => $swipe->id,
                'design_id' => $swipe->design_id,
                'design_label' => $swipe->design !== null ? self::designDisplayName($swipe->design) : null,
                'comment' => $swipe->comment,
                'actionable' => (bool) ($signals['actionable'] ?? false),
                'groups' => $groups,
            ];
        }

        return $interpretations;
    }

    /**
     * @return array<string, mixed>
     */
    private static function formatEvidenceCard(Swipe $swipe, bool $writerCited): array
    {
        /** @var Design $design */
        $design = $swipe->design;
        $capture = $design->currentCapture;
        $captureId = $capture?->id;

        return [
            'design_id' => $design->id,
            'site_name' => self::designDisplayName($design),
            'url' => $design->url,
            'verdict' => $swipe->verdict->value,
            'thumb_url' => DesignPresenter::captureUrl($captureId, 'thumb'),
            'fold_url' => DesignPresenter::captureUrl($captureId, 'fold'),
            'full_url' => DesignPresenter::captureUrl($captureId, 'full'),
            'blurhash' => $capture?->blurhash,
            'bg_color' => DesignPresenter::backgroundHex($capture),
            'chips' => $swipe->chips ?? [],
            'comment' => $swipe->comment,
            'writer_cited' => $writerCited,
        ];
    }

    /**
     * @param  Collection<int, Swipe>  $swipes
     * @param  Collection<string, Design>  $extraDesignsById
     * @param  list<string>  $pinnedIds
     * @param  list<string>  $excludedIds
     * @return array{liked: list<array<string, mixed>>, excluded: list<array<string, mixed>>, pinned_count: int, excluded_count: int}
     */
    private static function buildMoodboard(
        Collection $swipes,
        Collection $extraDesignsById,
        array $pinnedIds,
        array $excludedIds,
    ): array {
        $pinnedLookup = array_flip($pinnedIds);
        $excludedLookup = array_flip($excludedIds);

        $likedSwipes = [];
        foreach ($swipes as $idx => $swipe) {
            if ($swipe->design === null) {
                continue;
            }
            if (in_array($swipe->verdict, [SwipeVerdict::Like, SwipeVerdict::SuperLike], true)) {
                $likedSwipes[] = [
                    'swipe' => $swipe,
                    'design' => $swipe->design,
                    'design_id' => $swipe->design->id,
                    'order' => $idx,
                ];
            }
        }

        usort($likedSwipes, static function (array $a, array $b) use ($pinnedLookup): int {
            $aPinned = isset($pinnedLookup[$a['design_id']]) ? 0 : 1;
            $bPinned = isset($pinnedLookup[$b['design_id']]) ? 0 : 1;
            if ($aPinned !== $bPinned) {
                return $aPinned <=> $bPinned;
            }

            $aSuper = $a['swipe']->verdict === SwipeVerdict::SuperLike ? 0 : 1;
            $bSuper = $b['swipe']->verdict === SwipeVerdict::SuperLike ? 0 : 1;
            if ($aSuper !== $bSuper) {
                return $aSuper <=> $bSuper;
            }

            $pCmp = ($b['swipe']->predicted_p ?? 0.5) <=> ($a['swipe']->predicted_p ?? 0.5);

            return $pCmp !== 0 ? $pCmp : ($a['order'] <=> $b['order']);
        });

        $likedCards = [];
        $excludedCards = [];
        $seen = [];

        foreach ($likedSwipes as $entry) {
            $swipe = $entry['swipe'];
            $design = $entry['design'];
            $seen[$design->id] = true;

            $isPinned = isset($pinnedLookup[$design->id]);
            $isExcluded = isset($excludedLookup[$design->id]);

            $card = self::formatMoodboardCard($design, $swipe, $isPinned, $isExcluded);
            if ($isExcluded) {
                $excludedCards[] = $card;
            } else {
                $likedCards[] = $card;
            }
        }

        foreach ($pinnedIds as $pinnedId) {
            if (isset($seen[$pinnedId])) {
                continue;
            }
            $design = $extraDesignsById->get($pinnedId);
            if ($design instanceof Design) {
                $seen[$pinnedId] = true;
                $likedCards[] = self::formatMoodboardCard($design, null, true, false);
            }
        }

        foreach ($excludedIds as $excludedId) {
            if (isset($seen[$excludedId])) {
                continue;
            }
            $design = $extraDesignsById->get($excludedId);
            if ($design instanceof Design) {
                $seen[$excludedId] = true;
                $excludedCards[] = self::formatMoodboardCard($design, null, false, true);
            }
        }

        return [
            'liked' => $likedCards,
            'excluded' => $excludedCards,
            'pinned_count' => count($pinnedIds),
            'excluded_count' => count($excludedIds),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function formatMoodboardCard(
        Design $design,
        ?Swipe $swipe,
        bool $pinned,
        bool $excluded,
    ): array {
        $capture = $design->currentCapture;
        $captureId = $capture?->id;

        return [
            'design_id' => $design->id,
            'site_name' => self::designDisplayName($design),
            'host' => (string) (parse_url($design->url, PHP_URL_HOST) ?? $design->url),
            'url' => $design->url,
            'verdict' => $swipe?->verdict->value ?? 'like',
            'predicted_p' => $swipe?->predicted_p,
            'headline_summary' => $design->headline_summary,
            'description' => $design->description,
            'thumb_url' => DesignPresenter::captureUrl($captureId, 'thumb'),
            'fold_url' => DesignPresenter::captureUrl($captureId, 'fold'),
            'full_url' => DesignPresenter::captureUrl($captureId, 'full'),
            'blurhash' => $capture?->blurhash,
            'bg_color' => DesignPresenter::backgroundHex($capture),
            'chips' => $swipe !== null ? ($swipe->chips ?? []) : [],
            'comment' => $swipe?->comment,
            'pinned' => $pinned,
            'excluded' => $excluded,
        ];
    }

    /**
     * @param  array<string, float>  $posteriorMeans
     * @return list<array{value: string, label: string, feature: string, mean: float}>
     */
    private static function attributeOptions(?TaxonomyAttribute $attrDef, array $posteriorMeans): array
    {
        if ($attrDef === null || $attrDef->kind !== AttributeKind::Choice || ! is_array($attrDef->options)) {
            return [];
        }

        $options = [];
        foreach ($attrDef->options as $optKey => $optLabel) {
            $value = (string) $optKey;
            $label = $optLabel !== '' ? $optLabel : Str::headline($value);
            $feature = "{$attrDef->key}:{$value}";

            $options[] = [
                'value' => $value,
                'label' => $label,
                'feature' => $feature,
                'mean' => round($posteriorMeans[$feature] ?? 0.0, 4),
            ];
        }

        usort($options, static fn (array $a, array $b): int => $b['mean'] <=> $a['mean']);

        return $options;
    }

    private static function formatValueLabel(?TaxonomyAttribute $attrDef, string $value): string
    {
        if ($attrDef === null) {
            return Str::headline(str_replace('_', ' ', $value));
        }

        if ($attrDef->kind === AttributeKind::Choice && is_array($attrDef->options)) {
            return (string) ($attrDef->options[$value] ?? Str::headline(str_replace('_', ' ', $value)));
        }

        if ($attrDef->kind === AttributeKind::Score && is_array($attrDef->scale)) {
            if ($value === 'high' && is_string($attrDef->scale['max_label'] ?? null)) {
                return $attrDef->scale['max_label'];
            }
            if ($value === 'low' && is_string($attrDef->scale['min_label'] ?? null)) {
                return $attrDef->scale['min_label'];
            }
        }

        if ($attrDef->kind === AttributeKind::Tag) {
            return match ($value) {
                'yes' => 'Present',
                'no' => 'Avoided',
                default => Str::headline($value),
            };
        }

        return Str::headline(str_replace('_', ' ', $value));
    }

    private static function designDisplayName(Design $design): string
    {
        if (is_string($design->site_name) && trim($design->site_name) !== '') {
            return $design->site_name;
        }

        return (string) (parse_url($design->url, PHP_URL_HOST) ?? $design->url);
    }
}
