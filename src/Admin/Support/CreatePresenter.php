<?php

declare(strict_types=1);

namespace TasteLab\Admin\Support;

use App\Models\Taste\Design;
use App\Models\Taste\Generation;
use App\Models\Taste\Project;
use App\Models\User;
use TasteLab\Admin\Permissions;

/**
 * Shapes Create run review-sheet props for the Inertia page (SPEC §10.2.8).
 */
final class CreatePresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function pageProps(Project $project, User $user): array
    {
        $project->loadMissing(['owner', 'activeSession']);

        $briefs = Generation::query()
            ->where('project_id', $project->id)
            ->where('kind', 'brief')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $directionIds = $briefs->pluck('id')->all();
        $directions = Generation::query()
            ->where('project_id', $project->id)
            ->where('kind', 'direction')
            ->orderBy('created_at')
            ->get()
            ->filter(static fn (Generation $g): bool => in_array($g->parent_id, $directionIds, true))
            ->values();

        $images = Generation::query()
            ->where('project_id', $project->id)
            ->where('kind', 'image')
            ->orderBy('created_at')
            ->get()
            ->groupBy('parent_id');

        $referenceIds = [];

        foreach ($briefs as $brief) {
            foreach ((array) ($brief->reference_ids ?? []) as $id) {
                $referenceIds[] = (string) $id;
            }
        }

        $references = self::referenceCards(array_values(array_unique($referenceIds)));

        $runs = $briefs->map(static function (Generation $brief) use ($directions, $images, $project): array {
            $runDirections = $directions
                ->where('parent_id', $brief->id)
                ->map(static function (Generation $direction) use ($images, $project): array {
                    $clone = is_array($direction->clone_check) ? $direction->clone_check : null;
                    $cloneStatus = is_string($clone['status'] ?? null) ? $clone['status'] : null;
                    $reviewApproved = (($clone['review']['decision'] ?? null) === 'approved');
                    $reviewRejected = (($clone['review']['decision'] ?? null) === 'rejected');
                    $exportBlocked = $reviewRejected || ($cloneStatus !== 'passed' && ! $reviewApproved);

                    return [
                        'id' => $direction->id,
                        'title' => (string) (($direction->output['title'] ?? null) ?: 'Direction'),
                        'status' => $direction->status->value,
                        'model' => $direction->model,
                        'html_url' => route('sunrice.admin.taste.projects.generations.html', ['project' => $project->id, 'generation' => $direction->id]),
                        'fold_url' => route('sunrice.admin.taste.projects.generations.screenshots.show', ['project' => $project->id, 'generation' => $direction->id, 'variant' => 'fold']),
                        'full_url' => route('sunrice.admin.taste.projects.generations.screenshots.show', ['project' => $project->id, 'generation' => $direction->id, 'variant' => 'full']),
                        'mobile_url' => route('sunrice.admin.taste.projects.generations.screenshots.show', ['project' => $project->id, 'generation' => $direction->id, 'variant' => 'mobile']),
                        'leaning_traits' => (array) ($direction->output['leaning_traits'] ?? []),
                        'clone_check' => $clone,
                        'clone_status' => $cloneStatus,
                        'export_blocked' => $exportBlocked,
                        'clone_review_url' => route('sunrice.admin.taste.projects.generations.clone-review', ['project' => $project->id, 'generation' => $direction->id]),
                        'images' => ($images->get($direction->id) ?? collect())
                            ->map(static fn (Generation $img): array => [
                                'id' => $img->id,
                                'url' => route('sunrice.admin.taste.projects.generations.image', ['project' => $project->id, 'generation' => $img->id]),
                            ])
                            ->values()
                            ->all(),
                        'export_zip_url' => route('sunrice.admin.taste.projects.generations.export.zip', ['project' => $project->id, 'generation' => $direction->id]),
                    ];
                })
                ->values()
                ->all();

            $output = is_array($brief->output) ? $brief->output : [];

            return [
                'id' => $brief->id,
                'status' => $brief->status->value,
                'error' => $brief->error,
                'model' => $brief->model,
                'cost_usd' => $brief->cost_usd,
                'created_at' => $brief->created_at?->toIso8601String(),
                'progress' => is_array($output['progress'] ?? null) ? $output['progress'] : null,
                'brief' => is_array($output['brief'] ?? null) ? $output['brief'] : null,
                'reference_ids' => (array) ($brief->reference_ids ?? []),
                'trait_map' => $brief->trait_map,
                'directions' => $runDirections,
                'run_status_url' => route('sunrice.admin.taste.projects.create-runs.run-status', ['project' => $project->id, 'run' => $brief->id]),
                'tokens_json_url' => route('sunrice.admin.taste.projects.generations.tokens.json', ['project' => $project->id, 'generation' => $brief->id]),
                'tokens_css_url' => route('sunrice.admin.taste.projects.generations.tokens.css', ['project' => $project->id, 'generation' => $brief->id]),
                'brief_md_url' => route('sunrice.admin.taste.projects.generations.brief.md', ['project' => $project->id, 'generation' => $brief->id]),
            ];
        })->values()->all();

        return [
            'project' => ProjectPresenter::formatProject($project, []),
            'canManage' => $user->can('manageEvaluation', $project),
            'canRunCreate' => $user->can(Permissions::CREATE_RUN),
            'createImagesEnabled' => (bool) config('taste.create.images_enabled', false),
            'hasConfirmedProfile' => $project->confirmed_profile_id !== null,
            'runs' => $runs,
            'references' => $references,
            'status_url' => route('sunrice.admin.taste.projects.create-runs.status', ['project' => $project->id]),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     */
    private static function referenceCards(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $designs = Design::query()
            ->with('currentCapture')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $cards = [];

        foreach ($ids as $id) {
            $design = $designs->get($id);
            $captureId = $design?->current_capture_id;

            $cards[$id] = [
                'id' => $id,
                'site_name' => $design?->site_name,
                'url' => $design?->url,
                'thumb_url' => $captureId !== null
                    ? route('sunrice.admin.taste.library.captures.show', ['capture' => $captureId, 'variant' => 'thumb'])
                    : null,
            ];
        }

        return $cards;
    }
}
