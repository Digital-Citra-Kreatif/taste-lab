<?php

declare(strict_types=1);

namespace TasteLab\Admin\Support;

use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\SessionStatus;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Project;
use App\Models\User;
use App\Support\Taste\IndustryOptions;
use Sunrice\Admin\Activity\Activity;
use TasteLab\Admin\Permissions;

final class ProjectPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function showProps(Project $project, User $user, string $activeTab = 'brief'): array
    {
        $industries = IndustryOptions::all();

        $project->loadMissing([
            'owner:id,name,email',
            'activeSession.startFromProfile.project:id,name',
            'confirmedProfile:id,project_id,version,status,confirmed_at',
        ]);

        if ($project->activeSession !== null) {
            $project->activeSession->loadCount([
                'swipes as swipes_count' => fn ($query) => $query->whereNull('undone_at'),
                'swipes as non_skip_swipes_count' => fn ($query) => $query->whereNull('undone_at')
                    ->where('kind', 'swipe')
                    ->where('verdict', '!=', 'skip'),
            ]);
        }

        $sessions = $project->sessions()
            ->with([
                'archivedByUser:id,name',
                'startFromProfile.project:id,name',
            ])
            ->withCount([
                'swipes as swipes_count' => fn ($query) => $query->whereNull('undone_at'),
                'swipes as non_skip_swipes_count' => fn ($query) => $query->whereNull('undone_at')
                    ->where('kind', 'swipe')
                    ->where('verdict', '!=', 'skip'),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $canManage = $user->can('manageEvaluation', $project);

        $earlierProjects = $canManage
            ? Project::query()
                ->whereKeyNot($project->id)
                ->whereNotNull('confirmed_profile_id')
                ->whereHas('confirmedProfile', fn ($query) => $query->where('status', ProfileStatus::Confirmed->value))
                ->with(['confirmedProfile:id,project_id,version,confirmed_at,writer_output'])
                ->orderByDesc('updated_at')
                ->get(['id', 'name', 'client_name', 'industry', 'confirmed_profile_id'])
                ->map(function (Project $earlier) use ($industries): array {
                    $writerOutput = $earlier->confirmedProfile?->writer_output;
                    $summary = is_array($writerOutput) && is_string($writerOutput['summary'] ?? null)
                        ? $writerOutput['summary']
                        : null;

                    return [
                        'id' => $earlier->id,
                        'name' => $earlier->name,
                        'client_name' => $earlier->client_name,
                        'industry' => $earlier->industry,
                        'industry_label' => $earlier->industry !== null ? ($industries[$earlier->industry] ?? $earlier->industry) : null,
                        'confirmed_profile_id' => $earlier->confirmed_profile_id,
                        'confirmed_at' => $earlier->confirmedProfile?->confirmed_at?->toIso8601String(),
                        'summary' => $summary,
                    ];
                })
                ->values()
                ->all()
            : [];

        $history = Activity::query()
            ->where('subject_type', 'taste_project')
            ->where('subject_id', $project->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(function (Activity $entry): array {
                $changed = $entry->properties['changed'] ?? [];

                return [
                    'id' => $entry->id,
                    'source' => $entry->source,
                    'user_name' => $entry->user_name,
                    'action' => $entry->action,
                    'sentence' => $entry->sentence(),
                    'note' => $entry->note(),
                    'changed' => is_array($changed) ? array_values(array_filter($changed, 'is_string')) : [],
                    'created_at' => $entry->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        return [
            'project' => self::formatProject($project, $industries),
            'sessions' => $sessions->map(fn (EvaluationSession $session): array => self::formatSession($session))->values()->all(),
            'earlierProjects' => $earlierProjects,
            'history' => $history,
            'industries' => $industries,
            'activeTab' => $activeTab,
            'canManage' => $canManage,
            'canRunCreate' => $user->can(Permissions::CREATE_RUN),
        ];
    }

    /**
     * @param  array<string, string>  $industries
     * @return array<string, mixed>
     */
    public static function formatProject(Project $project, array $industries): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'client_name' => $project->client_name,
            'brief' => $project->brief,
            'industry' => $project->industry,
            'industry_label' => $project->industry !== null ? ($industries[$project->industry] ?? $project->industry) : null,
            'status' => $project->status->value,
            'active_session_id' => $project->active_session_id,
            'confirmed_profile_id' => $project->confirmed_profile_id,
            'owner' => $project->owner !== null ? [
                'id' => $project->owner->id,
                'name' => $project->owner->name,
            ] : null,
            'active_session' => $project->activeSession !== null ? self::formatSession($project->activeSession) : null,
            'confirmed_profile' => $project->confirmedProfile !== null ? [
                'id' => $project->confirmedProfile->id,
                'version' => $project->confirmedProfile->version,
                'confirmed_at' => $project->confirmedProfile->confirmed_at?->toIso8601String(),
            ] : null,
            'created_at' => $project->created_at?->toIso8601String(),
            'updated_at' => $project->updated_at?->toIso8601String(),
            'deleted_at' => $project->deleted_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function formatSession(EvaluationSession $session): array
    {
        $swipesCount = $session->getAttribute('swipes_count');
        $nonSkipSwipes = $session->getAttribute('non_skip_swipes_count');
        $nonSkipCount = is_numeric($nonSkipSwipes) ? (int) $nonSkipSwipes : 0;
        $minSwipes = (int) ($session->settings['min_swipes'] ?? config('taste.evaluation.min_swipes', 30));

        return [
            'id' => $session->id,
            'status' => $session->status->value,
            'start_mode' => $session->start_mode->value,
            'start_from_profile_id' => $session->start_from_profile_id,
            'start_from_project' => $session->startFromProfile?->project !== null ? [
                'id' => $session->startFromProfile->project->id,
                'name' => $session->startFromProfile->project->name,
            ] : null,
            'taxonomy_version' => $session->taxonomy_version,
            'seed' => $session->seed,
            'round' => $session->round,
            'swipes_count' => is_numeric($swipesCount) ? (int) $swipesCount : 0,
            'non_skip_swipes' => $nonSkipCount,
            'min_swipes' => $minSwipes,
            'can_conclude' => $session->status === SessionStatus::Running && $nonSkipCount >= $minSwipes,
            'stop_reason' => $session->stop_reason?->value,
            'convergence' => $session->convergence,
            'concluded_at' => $session->concluded_at?->toIso8601String(),
            'archived_at' => $session->archived_at?->toIso8601String(),
            'archived_reason' => $session->archived_reason,
            'archived_by' => $session->archivedByUser !== null ? [
                'id' => $session->archivedByUser->id,
                'name' => $session->archivedByUser->name,
            ] : null,
            'created_at' => $session->created_at?->toIso8601String(),
        ];
    }
}
