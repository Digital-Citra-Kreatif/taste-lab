<?php

declare(strict_types=1);

namespace App\Services\Taste;

use App\Enums\Taste\SessionStartMode;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Swipe;
use App\Services\Taste\Contracts\SessionInitializer;
use App\Services\Taste\Evaluation\ConvergenceFormatter;
use App\Services\Taste\Evaluation\DesignItemLoader;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Evaluation\LibraryStatsRepository;
use App\Services\Taste\Evaluation\PosteriorCodec;
use Illuminate\Support\Facades\Log;
use TasteLab\PreferenceEngine\Config\Settings;
use TasteLab\PreferenceEngine\Contracts\Item;
use TasteLab\PreferenceEngine\Convergence\AttributeAssessment;
use TasteLab\PreferenceEngine\Convergence\AttributeStatus;
use TasteLab\PreferenceEngine\Convergence\Convergence;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;
use TasteLab\PreferenceEngine\Selection\ColdStart;
use TasteLab\PreferenceEngine\Selection\SelectionPolicy;
use TasteLab\PreferenceEngine\Selection\SelectionRole;
use TasteLab\PreferenceEngine\Selection\Selector;
use TasteLab\PreferenceEngine\Support\Math;

/**
 * Real W9 SessionInitializer populating the initial/inherited/continued Posterior,
 * FeatureSpace hash, convergence snapshot, and Round 0 queue via preference-engine.
 */
final readonly class EvaluationSessionInitializer implements SessionInitializer
{
    public function __construct(
        private EngineSettingsFactory $settingsFactory,
        private FeatureSpaceBuilder $featureSpaces,
        private LibraryStatsRepository $stats,
        private DesignItemLoader $loader,
    ) {}

    public function initialize(EvaluationSession $session, ?EvaluationSession $previousSession = null): void
    {
        if (! $this->featureSpaces->hasModelAttributes($session->taxonomy_version)) {
            Log::warning('Skipping preference-engine initialization: no in-model taxonomy attributes exist for version.', [
                'session_id' => $session->id,
                'taxonomy_version' => $session->taxonomy_version,
            ]);

            return;
        }

        $space = $this->featureSpaces->build($session->taxonomy_version);
        $settings = $this->settingsFactory->fromSession($session);
        $rngSeed = $session->seed ?? random_int(1, 2_147_483_647);
        $session->seed = $rngSeed;
        $rng = Math::deterministicRandomizer("{$rngSeed}:round:0");

        $isColdStart = false;
        $focus = [];
        /** @var list<string> $excludedIds */
        $excludedIds = [];

        if ($session->start_mode === SessionStartMode::FromProject) {
            $profile = $session->startFromProfile
                ?? ($session->start_from_profile_id !== null ? Profile::query()->find($session->start_from_profile_id) : null);

            $inherited = $profile !== null
                ? PosteriorCodec::fromInheritedProfile($profile->effective_weights, $profile->export, $space, $settings)
                : null;

            if ($inherited === null) {
                Log::warning('Falling back to blank prior: start_from_profile effective_weights is empty.', [
                    'session_id' => $session->id,
                    'profile_id' => $session->start_from_profile_id,
                ]);
                $posterior = Posterior::initial($space, $settings);
                $isColdStart = true;
            } else {
                $posterior = $inherited;
                $focus = $this->leastCertainAttributes($posterior, $space, $settings);
            }
        } elseif ($session->start_mode === SessionStartMode::Continue) {
            if ($previousSession !== null && is_array($previousSession->posterior) && $previousSession->posterior !== []) {
                $posterior = PosteriorCodec::decode($previousSession->posterior, $space, $settings);
                /** @var list<string> $previousSeen */
                $previousSeen = Swipe::query()
                    ->where('session_id', $previousSession->id)
                    ->notUndone()
                    ->whereNotNull('design_id')
                    ->pluck('design_id')
                    ->all();
                $excludedIds = $previousSeen;
            } else {
                Log::warning('Falling back to blank prior: previous session has no posterior to continue.', [
                    'session_id' => $session->id,
                    'previous_session_id' => $previousSession?->id,
                ]);
                $posterior = Posterior::initial($space, $settings);
                $isColdStart = true;
            }
        } else {
            $posterior = Posterior::initial($space, $settings);
            $isColdStart = true;
        }

        $candidates = $this->loader->loadPublishedCandidates($space, $settings, $session->taxonomy_version, $excludedIds);
        if ($candidates === [] && $excludedIds !== []) {
            $candidates = $this->loader->loadPublishedCandidates($space, $settings, $session->taxonomy_version);
            $excludedIds = [];
        }

        if ($isColdStart) {
            $qualityScores = [];
            foreach ($candidates as $candidate) {
                $qualityScores[$candidate->id()] = $candidate->qualityScore();
            }

            $roundItems = (new ColdStart($settings))->firstRound(
                candidates: $candidates,
                space: $space,
                rng: $rng,
                stratifyAttribute: $settings->coldStartStratifyAttribute,
                qualityScores: $qualityScores,
            );
        } else {
            $selector = new Selector(
                settings: $settings,
                acquisition: $this->settingsFactory->acquisitionStrategy($space, $session),
                space: $space,
            );
            $policy = SelectionPolicy::fromSettings($settings, focus: $focus);
            $clusterAssignments = $this->stats->exploreClusterAssignments($settings);

            $selected = $selector->nextRoundDetailed(
                posterior: $posterior,
                candidates: $candidates,
                seen: [],
                policy: $policy,
                rng: $rng,
                clusterAssignments: $clusterAssignments,
            );
            $roundItems = array_map(static fn ($entry): Item => $entry->item, $selected);
            $roundRoles = [];
            foreach ($selected as $entry) {
                $roundRoles[$entry->item->id()] = $entry->role->value;
            }
        }

        $initialReport = (new Convergence($settings))->assess($posterior, $space, []);

        $session->feature_space_hash = $space->hash();
        $session->posterior = $posterior->toArray();
        $session->initial_posterior = $posterior->toArray();
        $session->round = 0;
        $session->round_queue = array_map(
            static fn (Item $item): string => $item->id(),
            $roundItems,
        );
        $session->convergence = ConvergenceFormatter::toArray($initialReport);

        $flags = is_array($session->flags) ? $session->flags : [];
        $flags['mixed_taste'] = $initialReport->mixedTaste;
        $flags['round_roles'] = $roundRoles ?? array_fill_keys(
            array_map(static fn (Item $item): string => $item->id(), $roundItems),
            SelectionRole::Explore->value,
        );
        $session->flags = $flags;
    }

    /**
     * @return list<string>
     */
    private function leastCertainAttributes(
        Posterior $posterior,
        FeatureSpace $space,
        Settings $settings,
    ): array {
        $report = (new Convergence($settings))->assess($posterior, $space, []);
        $attributes = $report->attributes;

        usort($attributes, static function (AttributeAssessment $a, AttributeAssessment $b): int {
            $aUnclear = $a->status === AttributeStatus::Unclear ? 0 : 1;
            $bUnclear = $b->status === AttributeStatus::Unclear ? 0 : 1;

            if ($aUnclear !== $bUnclear) {
                return $aUnclear <=> $bUnclear;
            }

            $cmp = $a->confidence <=> $b->confidence;

            return $cmp !== 0 ? $cmp : ($a->attributeKey <=> $b->attributeKey);
        });

        $unclear = array_values(array_filter(
            $attributes,
            static fn (AttributeAssessment $attr): bool => $attr->status === AttributeStatus::Unclear,
        ));

        $selected = $unclear !== [] ? $unclear : array_slice($attributes, 0, 4);

        return array_map(
            static fn (AttributeAssessment $attr): string => $attr->attributeKey,
            array_slice($selected, 0, 6),
        );
    }
}
