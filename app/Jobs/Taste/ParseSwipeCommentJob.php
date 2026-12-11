<?php

declare(strict_types=1);

namespace App\Jobs\Taste;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\SessionStatus;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Swipe;
use App\Models\Taste\TaxonomyAttribute;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\Evaluation\ConvergenceFormatter;
use App\Services\Taste\Evaluation\DesignItemLoader;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Evaluation\PosteriorCodec;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Decisions\Requests\DecisionRequestBuilder;
use TasteLab\PreferenceEngine\Convergence\Convergence;
use TasteLab\PreferenceEngine\Convergence\SwipeRecord;
use TasteLab\PreferenceEngine\Model\PreferenceModel;

/**
 * Parses a swipe's free-text comment via DecisionsRunner into per-group preference signals
 * and applies focused updates onto the session's current posterior (SPEC §8.6).
 */
final class ParseSwipeCommentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $swipeId,
        public readonly ?string $projectId = null,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            new EnforceAiBudget(AiCall::SCOPE_EVALUATION, $this->projectId),
        ];
    }

    public function handle(
        DecisionsRunner $decisions,
        BudgetGuard $budgets,
        EvaluateService $evaluate,
        EngineSettingsFactory $settingsFactory,
        FeatureSpaceBuilder $featureSpaces,
        DesignItemLoader $loader,
    ): void {
        $swipe = Swipe::query()
            ->with(['session', 'design.currentCapture', 'design.attributes'])
            ->find($this->swipeId);

        if ($swipe === null || $swipe->undone_at !== null || $swipe->parsed_signals !== null) {
            return;
        }

        $comment = $swipe->comment !== null ? trim($swipe->comment) : '';
        if ($comment === '') {
            return;
        }

        $session = $swipe->session;
        $design = $swipe->design;

        if ($session === null || $session->status === SessionStatus::Archived || $design === null) {
            return;
        }

        $budgets->assertWithinBudget(AiCall::SCOPE_EVALUATION, $session->project_id);

        $settings = $settingsFactory->fromSession($session);
        $groups = $this->resolveCommentGroups($session->taxonomy_version);
        if ($groups === []) {
            return;
        }

        $topTags = $this->extractTopTags($design, $session->taxonomy_version);
        $builder = Decisions::state([
            'comment' => $comment,
            'verdict' => $swipe->verdict->value,
            'design_description' => $design->description ?? $design->headline_summary ?? '',
            'top_tags' => $topTags,
        ]);

        $this->attachFoldImageIfAvailable($builder, $design);

        /** @var array<string, string> $questionToGroup */
        $questionToGroup = [];
        foreach ($groups as $group) {
            $questionKey = 'group_'.Str::snake($group);
            $questionToGroup[$questionKey] = $group;

            $builder->choice(
                $questionKey,
                "What does the user's comment say about the design's {$group}?",
                [
                    'praises' => 'The comment praises or expresses liking for this aspect.',
                    'criticizes' => 'The comment criticizes or dislikes this aspect.',
                    'not_mentioned' => 'The comment does not mention this aspect.',
                ],
            );
        }

        $builder->noul(
            'is_actionable_feedback',
            'Does this comment express specific, actionable visual design preference feedback?',
            'Yes, it communicates concrete feedback about visual traits or design preferences.',
            'No, it is off-topic, ambiguous, purely logistical, or not actionable design feedback.',
        );

        $result = $decisions->send(
            $builder,
            task: 'comment_parse',
            related: $swipe,
            projectId: $session->project_id,
            scope: AiCall::SCOPE_EVALUATION,
        );

        $response = $result->response;
        $threshold = $settings->commentSignalThreshold;
        $actionableAnswer = $response->noul('is_actionable_feedback');
        $actionable = $actionableAnswer->isYes($threshold);

        $groupSignals = [];
        $hasAppliedUpdates = false;

        foreach ($questionToGroup as $questionKey => $groupName) {
            $choice = $response->choice($questionKey);
            $pPraises = $choice->probabilityFor('praises');
            $pCriticizes = $choice->probabilityFor('criticizes');

            $appliedDirection = null;
            if ($actionable) {
                if ($pPraises >= $threshold && $pPraises >= $pCriticizes) {
                    $appliedDirection = 'like';
                    $hasAppliedUpdates = true;
                } elseif ($pCriticizes >= $threshold) {
                    $appliedDirection = 'dislike';
                    $hasAppliedUpdates = true;
                }
            }

            $groupSignals[$groupName] = [
                'choice' => $choice->choice,
                'probabilities' => $choice->probabilities,
                'applied_direction' => $appliedDirection,
            ];
        }

        $parsedSignals = [
            'is_actionable_feedback' => $actionableAnswer->probability,
            'actionable' => $actionable,
            'uncalibrated' => $result->uncalibrated,
            'model' => $response->model,
            'groups' => $groupSignals,
            'applied_at' => now()->toIso8601String(),
        ];

        DB::transaction(function () use (
            $swipe,
            $design,
            $parsedSignals,
            $hasAppliedUpdates,
            $evaluate,
            $settingsFactory,
            $featureSpaces,
            $loader,
        ): void {
            $lockedSwipe = Swipe::query()->whereKey($swipe->id)->lockForUpdate()->first();
            $lockedSession = EvaluationSession::query()->whereKey($swipe->session_id)->lockForUpdate()->first();

            if ($lockedSwipe === null || $lockedSession === null) {
                return;
            }

            if ($lockedSwipe->undone_at !== null || $lockedSwipe->parsed_signals !== null || $lockedSession->status === SessionStatus::Archived) {
                return;
            }

            $lockedSwipe->parsed_signals = $parsedSignals;
            $lockedSwipe->save();

            if (! $hasAppliedUpdates) {
                return;
            }

            $space = $featureSpaces->build($lockedSession->taxonomy_version);
            $settings = $settingsFactory->fromSession($lockedSession);
            $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
            $reopenedAtSwipes = isset($flags['reopened_at_swipes']) ? (int) $flags['reopened_at_swipes'] : null;

            $activeSwipes = Swipe::query()
                ->where('session_id', $lockedSession->id)
                ->notUndone()
                ->orderBy('round')
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            // If a round-end or conclusion refit has already occurred since this swipe was recorded,
            // rebuild via replay so the refitted posterior incorporates the newly parsed comment signals.
            if ($lockedSession->round > $lockedSwipe->round || $lockedSession->status === SessionStatus::Concluded) {
                $evaluate->replay($lockedSession, persist: true);
                $lockedSession->refresh();

                $convergence = is_array($lockedSession->convergence) ? $lockedSession->convergence : [];
                $shouldConclude = (bool) ($convergence['converged'] ?? false) || (bool) ($convergence['capped'] ?? false);

                if ($lockedSession->status === SessionStatus::Running && $reopenedAtSwipes === null && $shouldConclude) {
                    $evaluate->refitAndConclude($lockedSession, $space, $settings, $activeSwipes);
                }

                return;
            }

            $posterior = PosteriorCodec::decode($lockedSession->posterior, $space, $settings);
            $item = $loader->loadOne($design, $space, $settings, $lockedSession->taxonomy_version);
            $model = new PreferenceModel($settings);

            $updatedPosterior = $evaluate->applyParsedCommentSignals(
                $model,
                $posterior,
                $item->features(),
                $space,
                $parsedSignals,
                $settings,
            );

            $records = [];
            foreach ($activeSwipes as $activeSwipe) {
                $records[] = new SwipeRecord(
                    EvaluateService::toEngineVerdict($activeSwipe->verdict),
                    $activeSwipe->predicted_p ?? 0.5,
                    $activeSwipe->round,
                );
            }

            $previousMeter = isset($lockedSession->convergence['meter']) && is_numeric($lockedSession->convergence['meter'])
                ? (float) $lockedSession->convergence['meter']
                : null;

            $report = (new Convergence($settings))->assess($updatedPosterior, $space, $records, $previousMeter);

            $lockedSession->feature_space_hash = $space->hash();
            $lockedSession->posterior = $updatedPosterior->toArray();
            $lockedSession->convergence = ConvergenceFormatter::toArray($report);

            $flags['mixed_taste'] = $report->mixedTaste;
            $lockedSession->flags = $flags;
            $lockedSession->save();

            if ($reopenedAtSwipes === null && $report->shouldConclude()) {
                $evaluate->refitAndConclude($lockedSession, $space, $settings, $activeSwipes);
            }
        });
    }

    /**
     * @return list<string>
     */
    private function resolveCommentGroups(int $taxonomyVersion): array
    {
        /** @var list<string> $groups */
        $groups = TaxonomyAttribute::query()
            ->forVersion($taxonomyVersion)
            ->inPreferenceModel()
            ->where('kind', '!=', AttributeKind::Measured->value)
            ->ordered()
            ->pluck('group')
            ->unique()
            ->values()
            ->all();

        return $groups;
    }

    /**
     * @return array<string, string>
     */
    private function extractTopTags(Design $design, int $taxonomyVersion): array
    {
        /** @var array<string, DesignAttribute> $best */
        $best = [];

        foreach ($design->attributes as $attribute) {
            if ($attribute->taxonomy_version !== $taxonomyVersion || $attribute->source === AttributeSource::Measured) {
                continue;
            }

            $key = $attribute->attribute_key;
            if (! isset($best[$key]) || $attribute->source === AttributeSource::Manual) {
                $best[$key] = $attribute;
            }
        }

        $tags = [];
        foreach ($best as $key => $attribute) {
            if ($attribute->value !== null && $attribute->value !== '') {
                $tags[$key] = $attribute->value;
            }
        }

        return $tags;
    }

    private function attachFoldImageIfAvailable(DecisionRequestBuilder $builder, Design $design): void
    {
        $foldPath = $design->currentCapture?->fold_path;
        if ($foldPath === null || $foldPath === '') {
            return;
        }

        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));
        if (! $disk->exists($foldPath)) {
            return;
        }

        $bytes = $disk->get($foldPath);
        if (! is_string($bytes) || $bytes === '') {
            return;
        }

        $lower = strtolower($foldPath);
        $mime = match (true) {
            str_ends_with($lower, '.png') => 'image/png',
            str_ends_with($lower, '.jpg'), str_ends_with($lower, '.jpeg') => 'image/jpeg',
            default => 'image/webp',
        };

        $builder->image('data:'.$mime.';base64,'.base64_encode($bytes), 'fold');
    }
}
