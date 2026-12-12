<?php

declare(strict_types=1);

namespace App\Services\Taste\Profile;

use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\ProjectStatus;
use App\Enums\Taste\SessionStatus;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Models\User;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\EvaluationSessionService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Sunrice\Admin\Activity\ActivityLog;
use TasteLab\PreferenceEngine\Model\OverrideDirection;

/**
 * Coordinates review-board edits, copy-on-write branching after confirmation,
 * targeted refinement, writer regeneration, and profile confirmation (SPEC §9.2–9.4).
 */
final readonly class ProfileReviewService
{
    public function __construct(
        private ProfileWriterService $writer,
        private EvaluateService $evaluate,
        private EvaluationSessionService $sessionService,
        private FeatureSpaceBuilder $featureSpaces,
        private ActivityLog $activity,
    ) {}

    /**
     * Return $profile if still a draft, or clone a new draft version (copy-on-write)
     * when editing a confirmed or superseded profile (SPEC §9.3).
     */
    public function ensureEditableDraft(Profile $profile, ?User $actor = null): Profile
    {
        return DB::transaction(function () use ($profile, $actor): Profile {
            $locked = Profile::query()
                ->whereKey($profile->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === ProfileStatus::Draft) {
                return $locked;
            }

            $project = Project::query()
                ->whereKey($locked->project_id)
                ->lockForUpdate()
                ->firstOrFail();

            $nextVersion = ((int) Profile::query()
                ->where('project_id', $project->id)
                ->lockForUpdate()
                ->max('version')) + 1;

            $draft = Profile::query()->create([
                'project_id' => $locked->project_id,
                'session_id' => $locked->session_id,
                'version' => $nextVersion,
                'status' => ProfileStatus::Draft,
                'export' => $locked->export,
                'writer_output' => $locked->writer_output,
                'narrative_md' => $locked->narrative_md,
                'narrative_edited' => $locked->narrative_edited,
                'overrides' => $locked->overrides ?? [],
                'effective_weights' => $locked->effective_weights ?? [],
                'evidence_revision' => $locked->evidence_revision,
                'draft_stale' => $locked->draft_stale,
                'claim_reviews' => $locked->claim_reviews,
                'pinned_design_ids' => $locked->pinned_design_ids ?? [],
                'excluded_design_ids' => $locked->excluded_design_ids ?? [],
                'notes' => $locked->notes,
                'confirmed_by' => null,
                'confirmed_at' => null,
            ]);

            $this->activity->record(
                'branched profile',
                'taste_project',
                $project,
                $project->name,
                [
                    'note' => "Created draft v{$draft->version} from v{$locked->version} (copy-on-write)",
                    'profile_id' => $draft->id,
                    'source_profile_id' => $locked->id,
                    'actor_id' => $actor?->id,
                ],
            );

            return $draft;
        });
    }

    public function upsertOverride(
        Profile $profile,
        string $feature,
        OverrideDirection $direction,
        ?float $strength = null,
        ?User $actor = null,
    ): Profile {
        $session = $profile->session()->firstOrFail();
        $space = $this->featureSpaces->build($session->taxonomy_version);
        $featureIdx = $space->indexOf($feature);
        $featureDef = $featureIdx !== null ? ($space->features()[$featureIdx] ?? null) : null;

        if ($featureDef === null || $featureDef->isBias) {
            throw new InvalidArgumentException("Unknown or non-overridable feature [{$feature}].");
        }

        $target = $this->ensureEditableDraft($profile, $actor);

        $overrides = is_array($target->overrides) ? $target->overrides : [];
        $defaultStrength = (float) config('taste.evaluation.override_default_strength', 1.0);
        $resolvedStrength = $direction === OverrideDirection::Neutral
            ? 0.0
            : round(max(0.05, min(5.0, abs($strength ?? $defaultStrength))), 4);

        $overrides[$feature] = [
            'feature' => $feature,
            'attribute' => $featureDef->attributeKey,
            'value' => $featureDef->option,
            'direction' => $direction->value,
            'strength' => $resolvedStrength,
        ];

        $target->overrides = $overrides;
        $target->save();

        $synced = $this->writer->syncEffectiveState($target);

        $project = Project::query()->findOrFail($synced->project_id);
        $this->activity->record(
            'updated profile override',
            'taste_project',
            $project,
            $project->name,
            [
                'note' => "Set {$feature} → {$direction->value}",
                'profile_id' => $synced->id,
                'feature' => $feature,
                'direction' => $direction->value,
                'strength' => $resolvedStrength,
            ],
        );

        return $synced->fresh() ?? $synced;
    }

    /**
     * Draft-at-30 claim review: mark a provisional claim wrong, dependent
     * on context, or not mattering. `wrong` flips the claim via an
     * override, `doesnt_matter` neutralizes it, `depends` records the
     * annotation only. Confirmed profiles are branched copy-on-write,
     * never mutated.
     */
    public function markClaim(Profile $profile, string $feature, string $review, ?User $actor = null): Profile
    {
        if (! in_array($review, ['wrong', 'depends', 'doesnt_matter'], true)) {
            throw new InvalidArgumentException("Unsupported claim review [{$review}].");
        }

        $session = $profile->session()->firstOrFail();
        $space = $this->featureSpaces->build($session->taxonomy_version);
        if ($space->indexOf($feature) === null) {
            throw new InvalidArgumentException("Unknown feature [{$feature}].");
        }

        $target = $this->ensureEditableDraft($profile, $actor);

        $claims = is_array($target->claim_reviews) ? $target->claim_reviews : [];
        $claims[$feature] = [
            'review' => $review,
            'by' => $actor?->id,
            'at' => now()->toIso8601String(),
        ];
        $target->claim_reviews = $claims;
        $target->save();

        $weights = is_array($target->effective_weights) ? $target->effective_weights : [];
        $mean = is_numeric($weights[$feature] ?? null) ? (float) $weights[$feature] : 0.0;
        $currentDirection = $mean > 0.05 ? OverrideDirection::Like : ($mean < -0.05 ? OverrideDirection::Dislike : OverrideDirection::Neutral);

        $overrideDirection = match (true) {
            $review === 'doesnt_matter' => OverrideDirection::Neutral,
            $review === 'wrong' && $currentDirection === OverrideDirection::Like => OverrideDirection::Dislike,
            $review === 'wrong' && $currentDirection === OverrideDirection::Dislike => OverrideDirection::Like,
            default => null,
        };

        if ($overrideDirection !== null) {
            $target = $this->upsertOverride($target, $feature, $overrideDirection, 1.0, $actor);
            // upsertOverride synced a copy loaded before claim_reviews
            // was saved in this call path; re-stamp the review.
            $fresh = $target->fresh() ?? $target;
            $freshClaims = is_array($fresh->claim_reviews) ? $fresh->claim_reviews : [];
            $freshClaims[$feature] = $claims[$feature];
            $fresh->claim_reviews = $freshClaims;
            $fresh->save();

            return $fresh;
        }

        $synced = $this->writer->syncEffectiveState($target);
        $syncedClaims = is_array($synced->claim_reviews) ? $synced->claim_reviews : [];
        $syncedClaims[$feature] = $claims[$feature];
        $synced->claim_reviews = $syncedClaims;
        $synced->save();

        return $synced->fresh() ?? $synced;
    }

    /**
     * Correct Jev's interpretation of one swipe comment group. The
     * original applied direction is preserved; the session evidence is
     * rebuilt from snapshots and the (branched-if-needed) draft synced.
     * Confirmed profiles and their edits are never overwritten.
     */
    public function correctCommentInterpretation(
        Profile $profile,
        string $swipeId,
        string $group,
        ?string $direction,
        ?User $actor = null,
    ): Profile {
        if ($direction !== null && ! in_array($direction, ['like', 'dislike'], true)) {
            throw new InvalidArgumentException("Unsupported comment direction [{$direction}].");
        }

        $session = $profile->session()->firstOrFail();

        $swipe = Swipe::query()
            ->where('session_id', $session->id)
            ->whereKey($swipeId)
            ->firstOrFail();

        $signals = is_array($swipe->parsed_signals) ? $swipe->parsed_signals : null;
        $groups = is_array($signals['groups'] ?? null) ? $signals['groups'] : [];
        if ($signals === null || ! is_array($groups[$group] ?? null)) {
            throw new InvalidArgumentException("No parsed interpretation for group [{$group}] on this swipe.");
        }

        $entry = $groups[$group];
        $entry['original_applied_direction'] ??= $entry['applied_direction'] ?? null;
        $entry['applied_direction'] = $direction;
        $entry['corrected_by'] = $actor?->id;
        $entry['corrected_at'] = now()->toIso8601String();
        $groups[$group] = $entry;
        $signals['groups'] = $groups;
        if ($direction !== null) {
            $signals['actionable'] = true;
        }
        $swipe->parsed_signals = $signals;
        $swipe->save();

        DB::transaction(function () use ($session): void {
            $locked = EvaluationSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $locked->evidence_revision = (int) ($locked->evidence_revision ?? 0) + 1;
            $locked->save();
        });

        $this->evaluate->replay($session->fresh() ?? $session, persist: true);

        $target = $this->ensureEditableDraft($profile, $actor);
        $synced = $this->writer->syncEffectiveState($target);

        $this->activity->record(
            'corrected comment interpretation',
            'taste_project',
            $profile->project()->firstOrFail(),
            $profile->project()->firstOrFail()->name,
            [
                'note' => "Corrected {$group} interpretation on swipe {$swipeId} → ".($direction ?? 'none'),
                'profile_id' => $synced->id,
                'swipe_id' => $swipeId,
                'group' => $group,
                'direction' => $direction,
            ],
        );

        return $synced->fresh() ?? $synced;
    }

    public function removeOverride(Profile $profile, string $feature, ?User $actor = null): Profile
    {
        $target = $this->ensureEditableDraft($profile, $actor);

        $overrides = is_array($target->overrides) ? $target->overrides : [];
        if (array_key_exists($feature, $overrides)) {
            unset($overrides[$feature]);
            $target->overrides = $overrides;
            $target->save();
        }

        $synced = $this->writer->syncEffectiveState($target);

        $project = Project::query()->findOrFail($synced->project_id);
        $this->activity->record(
            'cleared profile override',
            'taste_project',
            $project,
            $project->name,
            [
                'note' => "Cleared override for {$feature}",
                'profile_id' => $synced->id,
                'feature' => $feature,
            ],
        );

        return $synced->fresh() ?? $synced;
    }

    public function updateMoodboard(
        Profile $profile,
        string $designId,
        string $action,
        ?User $actor = null,
    ): Profile {
        if (! in_array($action, ['pin', 'unpin', 'exclude', 'restore'], true)) {
            throw new InvalidArgumentException("Unsupported moodboard action [{$action}].");
        }

        $target = $this->ensureEditableDraft($profile, $actor);

        /** @var list<string> $pinned */
        $pinned = array_values(array_filter(
            is_array($target->pinned_design_ids) ? $target->pinned_design_ids : [],
            'is_string',
        ));
        /** @var list<string> $excluded */
        $excluded = array_values(array_filter(
            is_array($target->excluded_design_ids) ? $target->excluded_design_ids : [],
            'is_string',
        ));

        if ($action === 'pin') {
            if (! in_array($designId, $pinned, true)) {
                $pinned[] = $designId;
            }
            $excluded = array_values(array_filter($excluded, static fn (string $id): bool => $id !== $designId));
        } elseif ($action === 'unpin') {
            $pinned = array_values(array_filter($pinned, static fn (string $id): bool => $id !== $designId));
        } elseif ($action === 'exclude') {
            if (! in_array($designId, $excluded, true)) {
                $excluded[] = $designId;
            }
            $pinned = array_values(array_filter($pinned, static fn (string $id): bool => $id !== $designId));
        } else {
            $excluded = array_values(array_filter($excluded, static fn (string $id): bool => $id !== $designId));
        }

        $target->pinned_design_ids = $pinned;
        $target->excluded_design_ids = $excluded;
        $target->save();

        $project = Project::query()->findOrFail($target->project_id);
        $this->activity->record(
            'updated profile moodboard',
            'taste_project',
            $project,
            $project->name,
            [
                'note' => "{$action} reference {$designId}",
                'profile_id' => $target->id,
                'design_id' => $designId,
                'action' => $action,
            ],
        );

        return $target->fresh() ?? $target;
    }

    public function updateNarrative(Profile $profile, string $narrativeMd, ?User $actor = null): Profile
    {
        $target = $this->ensureEditableDraft($profile, $actor);

        $generatedNarrative = is_string($target->writer_output['narrative_md'] ?? null)
            ? $target->writer_output['narrative_md']
            : '';

        $target->narrative_md = $narrativeMd;
        $target->narrative_edited = trim($narrativeMd) !== trim($generatedNarrative);
        $target->save();

        $project = Project::query()->findOrFail($target->project_id);
        $this->activity->record(
            'edited profile narrative',
            'taste_project',
            $project,
            $project->name,
            [
                'note' => "Updated narrative on v{$target->version}",
                'profile_id' => $target->id,
            ],
        );

        return $target->fresh() ?? $target;
    }

    public function updateNotes(Profile $profile, ?string $notes, ?User $actor = null): Profile
    {
        $target = $this->ensureEditableDraft($profile, $actor);

        $trimmed = $notes !== null ? trim($notes) : '';
        $target->notes = $trimmed === '' ? null : $trimmed;
        $target->save();

        $project = Project::query()->findOrFail($target->project_id);
        $this->activity->record(
            'updated profile notes',
            'taste_project',
            $project,
            $project->name,
            [
                'note' => "Updated notes on v{$target->version}",
                'profile_id' => $target->id,
            ],
        );

        return $target->fresh() ?? $target;
    }

    public function regenerateText(Profile $profile, bool $replaceNarrative = false, ?User $actor = null): Profile
    {
        $target = $this->ensureEditableDraft($profile, $actor);
        $updated = $this->writer->regenerateForProfile($target, $replaceNarrative);

        $project = Project::query()->findOrFail($updated->project_id);
        $this->activity->record(
            'regenerated profile text',
            'taste_project',
            $project,
            $project->name,
            [
                'note' => "Regenerated profile v{$updated->version}",
                'profile_id' => $updated->id,
                'replaced_narrative' => $replaceNarrative,
            ],
        );

        return $updated->fresh() ?? $updated;
    }

    /**
     * Reopen the session with a targeted round focused on unclear and user-moved attributes (SPEC §9.3).
     *
     * @param  list<string>  $requestedFocus
     */
    public function refineWithMoreSwipes(
        Profile $profile,
        array $requestedFocus = [],
        ?User $actor = null,
        ?int $roundSize = null,
    ): EvaluationSession {
        $project = $profile->project()->firstOrFail();
        $session = $profile->session()->firstOrFail();

        if ($session->status === SessionStatus::Archived || $project->active_session_id !== $session->id) {
            throw new InvalidLifecycleTransitionException('Only the project’s active evaluation session can be refined with more swipes.');
        }

        if ($project->status === ProjectStatus::Done) {
            throw new InvalidLifecycleTransitionException('Cannot refine evaluation on a completed project.');
        }

        $focus = $this->resolveRefineFocus($profile, $requestedFocus);
        $reopened = $this->evaluate->keepGoing($session, $actor, $focus, $roundSize);

        $this->activity->record(
            'refined evaluation from profile',
            'taste_project',
            $project,
            $project->name,
            [
                'note' => $focus !== []
                    ? 'Targeted round focus: '.implode(', ', $focus)
                    : 'Continued session from profile review board',
                'profile_id' => $profile->id,
                'session_id' => $reopened->id,
                'focus' => $focus,
            ],
        );

        return $reopened;
    }

    /**
     * Confirm and lock a profile version, updating project.confirmed_profile_id and status -> profiled (SPEC §9.3).
     */
    public function confirm(Profile $profile, User $actor): Profile
    {
        $confirmed = DB::transaction(function () use ($profile, $actor): Profile {
            $project = Project::query()
                ->whereKey($profile->project_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($project->status === ProjectStatus::Done) {
                throw new InvalidLifecycleTransitionException('Cannot confirm a profile on a completed project.');
            }

            $target = Profile::query()
                ->whereKey($profile->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($target->status === ProfileStatus::Confirmed && $project->confirmed_profile_id === $target->id) {
                return $target;
            }

            Profile::query()
                ->where('project_id', $project->id)
                ->where('id', '!=', $target->id)
                ->where('status', ProfileStatus::Confirmed->value)
                ->update(['status' => ProfileStatus::Superseded->value]);

            $target->status = ProfileStatus::Confirmed;
            $target->confirmed_by = $actor->id;
            $target->confirmed_at = now();
            $target->save();

            return $target;
        });

        if ($confirmed->effective_weights === null || $confirmed->effective_weights === []) {
            $confirmed = $this->writer->syncEffectiveState($confirmed);
        }

        $project = Project::query()->findOrFail($confirmed->project_id);

        if (in_array($project->status, [ProjectStatus::Evaluating, ProjectStatus::Profiled], true)) {
            $this->sessionService->markProfiled($project, $confirmed);
        } else {
            $project->confirmed_profile_id = $confirmed->id;
            if ($project->status === ProjectStatus::Draft) {
                $project->status = ProjectStatus::Profiled;
            }
            $project->save();
        }

        $this->activity->record(
            'confirmed profile',
            'taste_project',
            $project,
            $project->name,
            [
                'note' => "Confirmed profile v{$confirmed->version}",
                'profile_id' => $confirmed->id,
                'version' => $confirmed->version,
            ],
        );

        return $confirmed->fresh() ?? $confirmed;
    }

    /**
     * @param  list<string>  $requestedFocus
     * @return list<string>
     */
    private function resolveRefineFocus(Profile $profile, array $requestedFocus): array
    {
        $focus = [];

        foreach ($requestedFocus as $target) {
            $trimmed = trim($target);
            if ($trimmed !== '' && ! in_array($trimmed, $focus, true)) {
                $focus[] = $trimmed;
            }
        }

        if ($focus !== []) {
            return $focus;
        }

        $export = is_array($profile->export) ? $profile->export : [];
        $unclear = is_array($export['unclear'] ?? null) ? $export['unclear'] : [];
        foreach ($unclear as $entry) {
            if (is_array($entry) && is_string($entry['attribute'] ?? null) && $entry['attribute'] !== '') {
                $attr = $entry['attribute'];
                if (! in_array($attr, $focus, true)) {
                    $focus[] = $attr;
                }
            }
        }

        $overrides = is_array($profile->overrides) ? $profile->overrides : [];
        foreach ($overrides as $key => $entry) {
            $attr = is_array($entry) && is_string($entry['attribute'] ?? null)
                ? $entry['attribute']
                : $key;
            if ($attr !== '' && ! in_array($attr, $focus, true)) {
                $focus[] = $attr;
            }
        }

        return $focus;
    }
}
