<?php

declare(strict_types=1);

namespace TasteLab\Admin\Support;

use App\Models\Taste\Design;
use App\Models\Taste\Generation;
use App\Models\Taste\Project;
use App\Models\Taste\TaxonomyAttribute;
use App\Models\User;
use Illuminate\Support\Collection;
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

        /** @var Collection<string, TaxonomyAttribute> $taxonomyByKey */
        $taxonomyByKey = TaxonomyAttribute::query()
            ->forVersion(1)
            ->get()
            ->keyBy('key');

        $runs = $briefs->map(static function (Generation $brief) use ($directions, $images, $project, $taxonomyByKey): array {
            $runDirections = $directions
                ->where('parent_id', $brief->id)
                ->map(static function (Generation $direction) use ($images, $project, $taxonomyByKey): array {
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
                        'leaning_trait_labels' => self::traitLabels((array) ($direction->output['leaning_traits'] ?? []), $taxonomyByKey),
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
                'trait_map' => self::traitMapLabels($brief->trait_map, $taxonomyByKey),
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
     * @param  array<mixed>  $traits
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     * @return list<string>
     */
    private static function traitLabels(array $traits, Collection $taxonomyByKey): array
    {
        $labels = [];

        foreach ($traits as $trait) {
            if (! is_string($trait)) {
                continue;
            }

            $label = self::traitLabel($trait, $taxonomyByKey);

            if ($label !== '' && ! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     */
    private static function traitLabel(string $feature, Collection $taxonomyByKey): string
    {
        $feature = trim($feature);

        if ($feature === '' || $feature === 'bias' || $feature === '_bias') {
            return '';
        }

        $parts = explode(':', $feature, 2);
        $attribute = $taxonomyByKey->get(trim($parts[0]));
        $label = $attribute !== null && $attribute->label !== ''
            ? $attribute->label
            : trim(ucfirst(str_replace('_', ' ', trim($parts[0]))));

        $rawValue = isset($parts[1]) ? trim($parts[1]) : null;

        if ($rawValue === null || $rawValue === '') {
            return $label;
        }

        $valueLabel = null;
        $options = $attribute !== null && is_array($attribute->options) ? $attribute->options : [];
        $option = $options[$rawValue] ?? null;
        $scale = $attribute !== null && is_array($attribute->scale) ? $attribute->scale : [];
        $scaleLabels = is_array($scale['labels'] ?? null) ? $scale['labels'] : [];

        if (is_string($option)) {
            $valueLabel = $option;
        } elseif (is_string($scaleLabels[$rawValue] ?? null)) {
            $valueLabel = $scaleLabels[$rawValue];
        }

        $valueLabel ??= trim(ucfirst((string) preg_replace('/\b3d\b/i', '3D', str_replace('_', ' ', $rawValue))));

        if ($label === '' || strcasecmp($valueLabel, $label) === 0) {
            return $label !== '' ? $label : $valueLabel;
        }

        return $label.': '.$valueLabel;
    }

    /**
     * Enrich a stored trait map with taxonomy labels for display, keeping
     * the raw keys/scores intact for any other consumers.
     *
     * @param  array<string, mixed>|null  $traitMap
     * @param  Collection<string, TaxonomyAttribute>  $taxonomyByKey
     * @return array<string, mixed>|null
     */
    private static function traitMapLabels(?array $traitMap, Collection $taxonomyByKey): ?array
    {
        if ($traitMap === null) {
            return null;
        }

        if (isset($traitMap['traits']) && is_array($traitMap['traits'])) {
            foreach ($traitMap['traits'] as $trait => $entry) {
                if (is_array($entry)) {
                    $traitMap['traits'][$trait] = $entry + [
                        'label' => self::traitLabel((string) $trait, $taxonomyByKey),
                    ];
                }
            }
        }

        $disliked = $traitMap['disliked_traits'] ?? null;
        $traitMap['disliked_trait_labels'] = is_array($disliked)
            ? self::traitLabels($disliked, $taxonomyByKey)
            : [];

        return $traitMap;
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
