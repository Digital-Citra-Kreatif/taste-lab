<?php

declare(strict_types=1);

namespace App\Services\Taste;

use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\ProjectStatus;
use App\Enums\Taste\SessionStartMode;
use App\Enums\Taste\SessionStatus;
use App\Events\Taste\SessionConcluded;
use App\Exceptions\Taste\ActiveSessionAlreadyExistsException;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\User;
use App\Services\Taste\Contracts\SessionInitializer;
use App\Support\Taste\IndustryOptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Sunrice\Admin\Activity\ActivityLog;

final class EvaluationSessionService
{
    public function __construct(
        private readonly SessionInitializer $initializer,
        private readonly ActivityLog $activity,
    ) {}

    public function start(
        Project $project,
        Model $swiper,
        SessionStartMode $mode = SessionStartMode::Blank,
        ?Profile $fromProfile = null,
        ?User $actor = null,
        ?int $seed = null,
    ): EvaluationSession {
        return DB::transaction(function () use ($project, $swiper, $mode, $fromProfile, $seed): EvaluationSession {
            $lockedProject = Project::query()
                ->whereKey($project->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProject->status === ProjectStatus::Done) {
                throw new InvalidLifecycleTransitionException('Cannot start an evaluation session on a completed project.');
            }

            $hasActive = EvaluationSession::query()
                ->where('project_id', $lockedProject->id)
                ->active()
                ->lockForUpdate()
                ->exists();

            if ($hasActive) {
                throw ActiveSessionAlreadyExistsException::forProject($lockedProject->id);
            }

            $previousSession = null;
            if ($mode === SessionStartMode::Continue) {
                $previousSession = EvaluationSession::query()
                    ->where('project_id', $lockedProject->id)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->first();

                if ($previousSession === null) {
                    throw new InvalidLifecycleTransitionException('Cannot continue because this project has no prior evaluation session.');
                }
            }

            $resolvedProfile = $this->resolveStartProfile($mode, $fromProfile);

            $session = $this->createSession(
                project: $lockedProject,
                swiper: $swiper,
                mode: $mode,
                fromProfile: $resolvedProfile,
                previousSession: $previousSession,
                seed: $seed,
            );

            $previousStatus = $lockedProject->status;
            $lockedProject->active_session_id = $session->id;
            $lockedProject->status = ProjectStatus::Evaluating;
            $lockedProject->save();

            $this->activity->record(
                'started evaluation',
                'taste_project',
                $lockedProject,
                $lockedProject->name,
                [
                    'note' => $this->startNote($mode, $resolvedProfile),
                    'session_id' => $session->id,
                    'start_mode' => $mode->value,
                    'start_from_profile_id' => $resolvedProfile?->id,
                ],
            );

            $this->recordStatusChangeIfChanged($lockedProject, $previousStatus, ProjectStatus::Evaluating);

            return $session;
        });
    }

    public function reset(
        Project $project,
        Model $swiper,
        ?User $actor = null,
        ?string $reason = null,
        SessionStartMode $mode = SessionStartMode::Blank,
        ?Profile $fromProfile = null,
        ?int $seed = null,
    ): EvaluationSession {
        return DB::transaction(function () use ($project, $swiper, $actor, $reason, $mode, $fromProfile, $seed): EvaluationSession {
            $lockedProject = Project::query()
                ->whereKey($project->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProject->status === ProjectStatus::Done) {
                throw new InvalidLifecycleTransitionException('Reset is not allowed once a project is marked done.');
            }

            $activeSession = EvaluationSession::query()
                ->where('project_id', $lockedProject->id)
                ->active()
                ->lockForUpdate()
                ->first();

            if ($activeSession === null) {
                throw new InvalidLifecycleTransitionException('Cannot reset because this project has no active evaluation session.');
            }

            $cleanReason = $this->normalizeReason($reason);

            $activeSession->status = SessionStatus::Archived;
            $activeSession->archived_at = now();
            $activeSession->archived_by = $actor?->id;
            $activeSession->archived_reason = $cleanReason;
            $activeSession->save();

            $this->supersedeProjectProfiles($lockedProject);

            $resolvedProfile = $this->resolveStartProfile($mode, $fromProfile);
            $previousSession = $mode === SessionStartMode::Continue ? $activeSession : null;

            $newSession = $this->createSession(
                project: $lockedProject,
                swiper: $swiper,
                mode: $mode,
                fromProfile: $resolvedProfile,
                previousSession: $previousSession,
                seed: $seed,
            );

            $previousStatus = $lockedProject->status;
            $lockedProject->active_session_id = $newSession->id;
            $lockedProject->confirmed_profile_id = null;
            $lockedProject->status = ProjectStatus::Evaluating;
            $lockedProject->save();

            $noteParts = [$this->startNote($mode, $resolvedProfile)];
            if ($cleanReason !== null) {
                $noteParts[] = "Reason: {$cleanReason}";
            }

            $this->activity->record(
                'reset evaluation',
                'taste_project',
                $lockedProject,
                $lockedProject->name,
                [
                    'note' => implode(' · ', $noteParts),
                    'archived_session_id' => $activeSession->id,
                    'new_session_id' => $newSession->id,
                    'reason' => $cleanReason,
                    'start_mode' => $mode->value,
                    'start_from_profile_id' => $resolvedProfile?->id,
                ],
            );

            $this->recordStatusChangeIfChanged($lockedProject, $previousStatus, ProjectStatus::Evaluating);

            return $newSession;
        });
    }

    public function restore(
        EvaluationSession $archivedSession,
        ?User $actor = null,
        ?string $reason = null,
    ): EvaluationSession {
        return DB::transaction(function () use ($archivedSession, $actor, $reason): EvaluationSession {
            $lockedProject = Project::query()
                ->whereKey($archivedSession->project_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProject->status === ProjectStatus::Done) {
                throw new InvalidLifecycleTransitionException('Cannot restore a session on a completed project.');
            }

            $targetSession = EvaluationSession::query()
                ->whereKey($archivedSession->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($targetSession->status !== SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Only archived sessions can be restored.');
            }

            $currentActive = EvaluationSession::query()
                ->where('project_id', $lockedProject->id)
                ->active()
                ->lockForUpdate()
                ->first();

            $archiveReason = $this->normalizeReason($reason) ?? 'Replaced when restoring an earlier session';

            if ($currentActive !== null) {
                $currentActive->status = SessionStatus::Archived;
                $currentActive->archived_at = now();
                $currentActive->archived_by = $actor?->id;
                $currentActive->archived_reason = $archiveReason;
                $currentActive->save();

                $this->supersedeProjectProfiles($lockedProject);
            }

            $targetSession->status = $targetSession->concluded_at !== null
                ? SessionStatus::Concluded
                : SessionStatus::Running;
            $targetSession->archived_at = null;
            $targetSession->archived_by = null;
            $targetSession->archived_reason = null;
            $targetSession->save();

            $previousStatus = $lockedProject->status;
            $lockedProject->active_session_id = $targetSession->id;
            $lockedProject->confirmed_profile_id = null;
            $lockedProject->status = ProjectStatus::Evaluating;
            $lockedProject->save();

            $this->activity->record(
                'restored evaluation',
                'taste_project',
                $lockedProject,
                $lockedProject->name,
                [
                    'note' => $currentActive !== null
                        ? "Restored session {$targetSession->id} (archived {$currentActive->id})"
                        : "Restored session {$targetSession->id}",
                    'restored_session_id' => $targetSession->id,
                    'archived_session_id' => $currentActive?->id,
                ],
            );

            $this->recordStatusChangeIfChanged($lockedProject, $previousStatus, ProjectStatus::Evaluating);

            return $targetSession;
        });
    }

    public function conclude(EvaluationSession $session, ?User $actor = null): EvaluationSession
    {
        return DB::transaction(function () use ($session, $actor): EvaluationSession {
            $lockedProject = Project::query()
                ->whereKey($session->project_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProject->status === ProjectStatus::Done) {
                throw new InvalidLifecycleTransitionException('Cannot conclude a session on a completed project.');
            }

            $lockedSession = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->status === SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Cannot conclude an archived session.');
            }

            if ($lockedSession->status === SessionStatus::Concluded) {
                return $lockedSession;
            }

            $lockedSession->status = SessionStatus::Concluded;
            $lockedSession->concluded_at = now();
            $lockedSession->save();

            $this->activity->record(
                'concluded evaluation',
                'taste_project',
                $lockedProject,
                $lockedProject->name,
                [
                    'note' => "Round {$lockedSession->round}",
                    'session_id' => $lockedSession->id,
                ],
            );

            DB::afterCommit(static function () use ($lockedSession, $actor): void {
                SessionConcluded::dispatch($lockedSession, $actor);
            });

            return $lockedSession;
        });
    }

    public function reopen(EvaluationSession $session, ?User $actor = null): EvaluationSession
    {
        return DB::transaction(function () use ($session): EvaluationSession {
            $lockedProject = Project::query()
                ->whereKey($session->project_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProject->status === ProjectStatus::Done) {
                throw new InvalidLifecycleTransitionException('Cannot reopen a session on a completed project.');
            }

            $lockedSession = EvaluationSession::query()
                ->whereKey($session->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->status === SessionStatus::Archived) {
                throw new InvalidLifecycleTransitionException('Archived sessions must be restored before reopening.');
            }

            if ($lockedSession->status === SessionStatus::Running) {
                return $lockedSession;
            }

            $flags = is_array($lockedSession->flags) ? $lockedSession->flags : [];
            $flags['kept_going'] = true;

            $lockedSession->status = SessionStatus::Running;
            $lockedSession->concluded_at = null;
            $lockedSession->stop_reason = null;
            $lockedSession->flags = $flags;
            $lockedSession->save();

            $previousStatus = $lockedProject->status;
            if ($previousStatus !== ProjectStatus::Evaluating) {
                $lockedProject->status = ProjectStatus::Evaluating;
                $lockedProject->save();
                $this->recordStatusChangeIfChanged($lockedProject, $previousStatus, ProjectStatus::Evaluating);
            }

            $this->activity->record(
                'reopened evaluation',
                'taste_project',
                $lockedProject,
                $lockedProject->name,
                [
                    'note' => "Round {$lockedSession->round}",
                    'session_id' => $lockedSession->id,
                ],
            );

            return $lockedSession;
        });
    }

    public function markProfiled(Project $project, Profile $confirmedProfile): Project
    {
        return DB::transaction(function () use ($project, $confirmedProfile): Project {
            $lockedProject = Project::query()
                ->whereKey($project->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertCanTransition($lockedProject->status, ProjectStatus::Profiled);

            $lockedProfile = Profile::query()
                ->whereKey($confirmedProfile->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProfile->project_id !== $lockedProject->id) {
                throw new InvalidLifecycleTransitionException('Confirmed profile must belong to the same project.');
            }

            if ($lockedProfile->status !== ProfileStatus::Confirmed) {
                throw new InvalidLifecycleTransitionException('Profile must be confirmed before moving project to profiled.');
            }

            $previousStatus = $lockedProject->status;
            $lockedProject->confirmed_profile_id = $lockedProfile->id;
            $lockedProject->status = ProjectStatus::Profiled;
            $lockedProject->save();

            $this->recordStatusChangeIfChanged($lockedProject, $previousStatus, ProjectStatus::Profiled);

            return $lockedProject;
        });
    }

    public function markDesigning(Project $project): Project
    {
        return $this->transitionStatus($project, ProjectStatus::Designing);
    }

    public function markDone(Project $project): Project
    {
        return $this->transitionStatus($project, ProjectStatus::Done);
    }

    public function transitionStatus(Project $project, ProjectStatus $to): Project
    {
        return DB::transaction(function () use ($project, $to): Project {
            $lockedProject = Project::query()
                ->whereKey($project->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProject->status === $to) {
                return $lockedProject;
            }

            $this->assertCanTransition($lockedProject->status, $to);

            $previousStatus = $lockedProject->status;
            $lockedProject->status = $to;
            $lockedProject->save();

            $this->recordStatusChangeIfChanged($lockedProject, $previousStatus, $to);

            return $lockedProject;
        });
    }

    public static function canTransition(ProjectStatus $from, ProjectStatus $to): bool
    {
        if ($from === $to) {
            return true;
        }

        return match ($from) {
            ProjectStatus::Draft => $to === ProjectStatus::Evaluating,
            ProjectStatus::Evaluating => $to === ProjectStatus::Profiled,
            ProjectStatus::Profiled => in_array($to, [ProjectStatus::Evaluating, ProjectStatus::Designing], true),
            ProjectStatus::Designing => in_array($to, [ProjectStatus::Evaluating, ProjectStatus::Done], true),
            ProjectStatus::Done => false,
        };
    }

    private function assertCanTransition(ProjectStatus $from, ProjectStatus $to): void
    {
        if (! self::canTransition($from, $to)) {
            throw new InvalidLifecycleTransitionException(sprintf(
                'Invalid project status transition from [%s] to [%s].',
                $from->value,
                $to->value,
            ));
        }
    }

    private function resolveStartProfile(SessionStartMode $mode, ?Profile $fromProfile): ?Profile
    {
        if ($mode !== SessionStartMode::FromProject) {
            return null;
        }

        if ($fromProfile === null) {
            throw new InvalidLifecycleTransitionException('A confirmed profile is required when starting from an earlier project.');
        }

        $freshProfile = Profile::query()
            ->with('project')
            ->whereKey($fromProfile->getKey())
            ->first();

        if ($freshProfile === null || $freshProfile->status !== ProfileStatus::Confirmed) {
            throw new InvalidLifecycleTransitionException('Selected earlier project profile must be confirmed.');
        }

        return $freshProfile;
    }

    private function createSession(
        Project $project,
        Model $swiper,
        SessionStartMode $mode,
        ?Profile $fromProfile,
        ?EvaluationSession $previousSession,
        ?int $seed,
    ): EvaluationSession {
        /** @var array<string, mixed> $evaluationDefaults */
        $evaluationDefaults = config('taste.evaluation', []);

        $session = new EvaluationSession([
            'project_id' => $project->id,
            'swiper_type' => $swiper->getMorphClass(),
            'swiper_id' => (string) $swiper->getKey(),
            'status' => SessionStatus::Running,
            'start_mode' => $mode,
            'start_from_profile_id' => $fromProfile?->id,
            'taxonomy_version' => IndustryOptions::currentTaxonomyVersion(),
            'feature_space_hash' => null,
            'seed' => $seed ?? random_int(1, 2_147_483_647),
            'posterior' => null,
            'round' => 0,
            'round_queue' => null,
            'convergence' => null,
            'flags' => null,
            'settings' => $evaluationDefaults,
        ]);
        $session->save();

        $this->initializer->initialize($session, $previousSession);

        if ($session->isDirty()) {
            $session->save();
        }

        return $session;
    }

    private function supersedeProjectProfiles(Project $project): void
    {
        Profile::query()
            ->where('project_id', $project->id)
            ->where('status', '!=', ProfileStatus::Superseded->value)
            ->update(['status' => ProfileStatus::Superseded->value]);
    }

    private function recordStatusChangeIfChanged(Project $project, ProjectStatus $from, ProjectStatus $to): void
    {
        if ($from === $to) {
            return;
        }

        $this->activity->record(
            'changed status',
            'taste_project',
            $project,
            $project->name,
            [
                'note' => "{$from->value} → {$to->value}",
                'from' => $from->value,
                'to' => $to->value,
            ],
        );
    }

    private function startNote(SessionStartMode $mode, ?Profile $fromProfile): string
    {
        return match ($mode) {
            SessionStartMode::Blank => 'Start mode: blank',
            SessionStartMode::FromProject => sprintf(
                'Start mode: from project "%s"',
                $fromProfile !== null
                    ? ($fromProfile->project !== null ? $fromProfile->project->name : $fromProfile->project_id)
                    : 'unknown',
            ),
            SessionStartMode::Continue => 'Start mode: continue last session',
        };
    }

    private function normalizeReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $trimmed = trim($reason);

        return $trimmed === '' ? null : $trimmed;
    }
}
