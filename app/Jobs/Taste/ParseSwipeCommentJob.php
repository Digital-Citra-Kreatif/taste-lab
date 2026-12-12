<?php

declare(strict_types=1);

namespace App\Jobs\Taste;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\SessionStatus;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Swipe;
use App\Models\Taste\TaxonomyAttribute;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Profile\ProfileReviewService;
use App\Services\Taste\Profile\ProfileWriterService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Decisions\Facades\Decisions;
use TasteLab\Decisions\Requests\DecisionRequestBuilder;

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
        ProfileWriterService $writer,
        ProfileReviewService $review,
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
            $parsedSignals,
            $hasAppliedUpdates,
            $evaluate,
            $writer,
            $review,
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

            $wasConcluded = $lockedSession->status === SessionStatus::Concluded;
            $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
            $reopenedAtSwipes = isset($flags['reopened_at_swipes']) ? (int) $flags['reopened_at_swipes'] : null;

            // Version the evidence: any draft written before this signal
            // landed is now behind the session revision.
            $lockedSession->evidence_revision = (int) ($lockedSession->evidence_revision ?? 0) + 1;
            $lockedSession->save();

            // Always rebuild deterministically from snapshots rather than
            // applying onto whatever posterior happens to be current:
            // a round-end or conclusion refit may already have occurred
            // since this swipe, and replay incorporates the signal at
            // its correct sequence position either way.
            $evaluate->replay($lockedSession, persist: true);
            $lockedSession->refresh();

            if ($wasConcluded) {
                $this->rebuildDraftAfterComment($lockedSession, $writer, $review);

                return;
            }

            $convergence = is_array($lockedSession->convergence) ? $lockedSession->convergence : [];
            $shouldConclude = (bool) ($convergence['converged'] ?? false) || (bool) ($convergence['capped'] ?? false);

            if ($lockedSession->status === SessionStatus::Running && $reopenedAtSwipes === null && $shouldConclude) {
                $activeSwipes = EvaluateService::orderedEvidenceQuery($lockedSession->id)
                    ->notUndone()
                    ->get();
                $evaluate->refitAndConclude($lockedSession, null, null, $activeSwipes);
            }
        });
    }

    /**
     * A late comment landed after conclusion: bring the draft profile
     * back in line with the session evidence revision.
     *
     * - Draft without edits: full writer regeneration.
     * - Draft with edited narrative: sync export/weights only, keeping
     *   the user's narrative and overrides intact.
     * - Confirmed/superseded profile: never touched — branch a draft
     *   copy-on-write and sync the branch instead.
     * On any rebuild failure the draft stays visibly stale
     * (draft_stale) for the review board rather than silently wrong.
     */
    private function rebuildDraftAfterComment(
        EvaluationSession $session,
        ProfileWriterService $writer,
        ProfileReviewService $review,
    ): void {
        $latest = Profile::query()
            ->where('project_id', $session->project_id)
            ->where('session_id', $session->id)
            ->orderByDesc('version')
            ->first();

        if ($latest === null) {
            return;
        }

        $currentRevision = (int) ($session->fresh()->evidence_revision ?? 0);

        if ($latest->evidence_revision === $currentRevision && ! $latest->draft_stale) {
            return;
        }

        try {
            if ($latest->status === ProfileStatus::Draft) {
                if ($latest->narrative_edited) {
                    $writer->syncEffectiveState($latest);
                } else {
                    $writer->regenerateForProfile($latest, replaceNarrative: true);
                }
            } else {
                $draft = $review->ensureEditableDraft($latest);
                $writer->syncEffectiveState($draft);
            }
        } catch (\Throwable $exception) {
            Log::warning('Late comment rebuild failed; draft left stale.', [
                'session_id' => $session->id,
                'profile_id' => $latest->id,
                'error' => $exception->getMessage(),
            ]);

            $latest->draft_stale = true;
            $latest->save();
        }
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
