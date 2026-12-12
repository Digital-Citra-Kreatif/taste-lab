<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use App\Enums\Taste\GenerationKind;
use App\Enums\Taste\GenerationStatus;
use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\ProjectStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\Design;
use App\Models\Taste\Generation;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\Taste\Swipe;
use App\Services\Taste\Create\Rendering\DirectionRenderer;
use App\Services\Taste\Evaluation\DesignItemLoader;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Orchestrates one Create run (SPEC §10.2): reference set → trait map →
 * brief+tokens → page directions → optional images → render → clone
 * check (one regeneration naming the failing reference). Progress is
 * written onto the brief generation row for the review sheet to poll.
 */
final readonly class CreateRunService
{
    public function __construct(
        private ReferenceSetSelector $selector,
        private TraitMapBuilder $traitMapBuilder,
        private CreateBriefService $briefs,
        private DirectionGenerationService $directions,
        private ImageGenerationService $images,
        private CloneCheckService $cloneCheck,
        private DirectionRenderer $renderer,
        private FeatureSpaceBuilder $featureSpaces,
        private DesignItemLoader $loader,
        private EngineSettingsFactory $settingsFactory,
    ) {}

    /**
     * Create (or return the active) idempotent pending brief row for a
     * user+project+confirmed-profile tuple, before any job is dispatched.
     * A second submit while a run is pending/processing returns the same
     * row and must not dispatch another paid job.
     *
     * @param  array{generate_images?: bool, directions_count?: int, reference_count?: int}  $options
     * @return array{0: Generation, 1: bool} the brief row and whether it was newly created
     */
    public function createPendingRun(Project $project, Profile $profile, int $userId, array $options = []): array
    {
        LocalCreateDisk::assertLocal();

        $generateImages = $this->effectiveGenerateImages($options);
        $idempotencyKey = hash('sha256', implode('|', [(string) $userId, $project->id, $profile->id]));

        $active = Generation::query()
            ->where('project_id', $project->id)
            ->where('profile_id', $profile->id)
            ->where('created_by', $userId)
            ->where('kind', GenerationKind::Brief->value)
            ->whereIn('status', [GenerationStatus::Pending->value, GenerationStatus::Processing->value])
            ->orderByDesc('created_at')
            ->first();

        if ($active !== null) {
            return [$active, false];
        }

        $terminalWithKey = Generation::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($terminalWithKey !== null) {
            // Free the base key for a new intentional run; the released
            // row keeps a unique tombstone key for audit.
            $terminalWithKey->forceFill(['idempotency_key' => 'released:'.$terminalWithKey->id])->save();
        }

        $briefGeneration = new Generation([
            'project_id' => $project->id,
            'profile_id' => $profile->id,
            'kind' => GenerationKind::Brief,
            'status' => GenerationStatus::Pending,
            'idempotency_key' => $idempotencyKey,
            'created_by' => $userId,
            'output' => [
                'progress' => $this->progress('queued', $generateImages),
                'options' => ['generate_images' => $generateImages],
            ],
        ]);

        try {
            $briefGeneration->save();
        } catch (UniqueConstraintViolationException $e) {
            $existing = Generation::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                return [$existing, false];
            }

            throw $e;
        }

        return [$briefGeneration, true];
    }

    /**
     * @param  array{generate_images?: bool, directions_count?: int, reference_count?: int}  $options
     */
    public function run(Project $project, ?Profile $profile = null, array $options = [], ?Generation $briefGeneration = null): Generation
    {
        LocalCreateDisk::assertLocal();

        $profile ??= $project->confirmedProfile;

        if ($profile === null) {
            throw new RuntimeException('Create requires a confirmed taste profile. Confirm the profile on the review board first.');
        }

        if ($profile->status !== ProfileStatus::Confirmed) {
            throw new RuntimeException('Create requires a confirmed taste profile; profile ['.$profile->id.'] is '.$profile->status->value.'.');
        }

        $disk = LocalCreateDisk::assertLocal();
        $threshold = (float) config('taste.create.liked_mean_threshold', 0.45);
        $coverageThreshold = (float) config('taste.create.trait_coverage_threshold', 0.10);
        $maxShare = (float) config('taste.create.reference_max_trait_share', 0.25);
        $generateImages = $this->effectiveGenerateImages($options);
        $directionsCount = max(1, $options['directions_count'] ?? (int) config('taste.create.directions_count', 2));

        if ($briefGeneration !== null) {
            if ($briefGeneration->project_id !== $project->id
                || $briefGeneration->profile_id !== $profile->id
                || $briefGeneration->kind !== GenerationKind::Brief) {
                throw new RuntimeException('Create run ['.$briefGeneration->id.'] does not belong to this project and confirmed profile.');
            }

            // Atomic pending -> processing claim: only one execution may
            // own a run, however many workers were dispatched for it.
            $claimed = Generation::query()
                ->where('id', $briefGeneration->id)
                ->where('status', GenerationStatus::Pending->value)
                ->update([
                    'status' => GenerationStatus::Processing->value,
                    'updated_at' => now(),
                ]);

            if ($claimed !== 1) {
                $briefGeneration->refresh();

                throw new RuntimeException('Create run ['.$briefGeneration->id.'] has already been executed (status: '.$briefGeneration->status->value.'); refusing to run it again.');
            }

            $briefGeneration->refresh();
        } else {
            $briefGeneration = new Generation([
                'project_id' => $project->id,
                'profile_id' => $profile->id,
                'kind' => GenerationKind::Brief,
                'status' => GenerationStatus::Processing,
                'output' => ['progress' => $this->progress('references', $generateImages)],
            ]);
            $briefGeneration->save();
        }

        try {
            $weights = is_array($profile->effective_weights) ? $profile->effective_weights : [];
            $likedTraits = [];
            $dislikedTraits = [];

            foreach ($weights as $feature => $mean) {
                if ($feature === 'bias' || $feature === '_bias' || ! is_numeric($mean)) {
                    continue;
                }

                if ((float) $mean >= $threshold) {
                    $likedTraits[(string) $feature] = (float) $mean;
                } elseif ((float) $mean <= -$threshold) {
                    $dislikedTraits[] = (string) $feature;
                }
            }

            if ($likedTraits === []) {
                throw new ReferenceSetException('The confirmed effective profile has no liked traits above the threshold; Create needs liked features to synthesize from.');
            }

            $this->setProgress($briefGeneration, 'references', $generateImages);

            $poolIds = $this->referencePool($profile);
            $session = $profile->session()->firstOrFail();
            $space = $this->featureSpaces->build($session->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($session);
            $items = $this->loader->loadByIds($poolIds, $space, $settings, $session->taxonomy_version);

            $scores = [];

            foreach ($items as $id => $item) {
                $byName = [];

                foreach ($item->features()->names() as $index => $name) {
                    $byName[$name] = $item->features()->values()[$index];
                }

                $scores[$id] = $byName;
            }

            $selected = $this->selector->select(
                traitWeights: $likedTraits,
                candidateScores: $scores,
                pinnedIds: is_array($profile->pinned_design_ids) ? $profile->pinned_design_ids : [],
                excludedIds: is_array($profile->excluded_design_ids) ? $profile->excluded_design_ids : [],
                targetCount: $options['reference_count'] ?? (int) config('taste.create.reference_count', 6),
                minCount: (int) config('taste.create.reference_min_count', 4),
                maxCount: (int) config('taste.create.reference_max_count', 8),
                coverageThreshold: $coverageThreshold,
            );

            $covered = $this->selector->coveredTraits($selected, $scores, $coverageThreshold);
            $mappableTraits = array_values(array_filter(
                array_keys($likedTraits),
                static fn (string $trait): bool => isset($covered[$trait]),
            ));

            if ($mappableTraits === []) {
                throw new ReferenceSetException('No liked trait is exhibited by the selected references; cannot build a trait map.');
            }

            // Some trait counts are infeasible under the citation cap for the
            // selected reference count (e.g. 7 traits, cap 1, 6 references);
            // keep the strongest traits within capacity, rest are uncovered.
            $mappableTraits = TraitMapBuilder::fitWithinCapacity($mappableTraits, $likedTraits, count($selected), $maxShare);

            $built = $this->traitMapBuilder->build($mappableTraits, $scores, $selected, $maxShare);

            if ($built['violations'] !== []) {
                throw new ReferenceSetException('Trait map violates the reference cap: '.implode(' | ', $built['violations']));
            }

            $this->traitMapBuilder->assertWithinCap($built['trait_map'], count($mappableTraits), $maxShare);

            $referenceSummaries = $this->referenceSummaries($selected, $items, $built['trait_map']);

            $this->setProgress($briefGeneration, 'brief', $generateImages);
            $brief = $this->briefs->generate(
                project: $project,
                profile: $profile,
                traitMap: $built['trait_map'],
                dislikedTraits: $dislikedTraits,
                references: $referenceSummaries,
                related: $briefGeneration,
            );

            $briefGeneration->fill([
                'reference_ids' => $selected,
                'trait_map' => [
                    // Planned inspiration handed to the generator, not a
                    // verified claim about what the output actually used.
                    'attribution' => 'intended_influence',
                    'traits' => $built['trait_map'],
                    'citations' => $built['citations'],
                    'uncovered_traits' => array_values(array_diff(array_keys($likedTraits), $mappableTraits)),
                    'disliked_traits' => $dislikedTraits,
                ],
                'output' => [
                    'brief' => $brief,
                    'progress' => $this->progress('directions', $generateImages),
                ],
                'tier' => $brief['tier'] ?? 'create',
                'model' => $brief['model'] ?? null,
                'status' => GenerationStatus::Processing,
            ]);
            $briefGeneration->save();

            $traitKeys = array_keys($built['trait_map']);
            $totalCost = 0.0;

            for ($index = 0; $index < $directionsCount; $index++) {
                $leaning = [];

                foreach ($traitKeys as $position => $trait) {
                    if ($position % $directionsCount === $index) {
                        $leaning[] = $trait;
                    }
                }

                $this->setProgress($briefGeneration, 'directions', $generateImages);
                $direction = $this->buildDirection(
                    project: $project,
                    profile: $profile,
                    briefGeneration: $briefGeneration,
                    brief: $brief,
                    traitMap: $built['trait_map'],
                    leaningTraits: $leaning,
                    index: $index,
                    generateImages: $generateImages,
                    disk: $disk,
                );
                $totalCost += (float) ($direction->cost_usd ?? 0.0);
            }

            $this->setProgress($briefGeneration, 'done', $generateImages);
            $output = $briefGeneration->output ?? [];
            $output['progress'] = $this->progress('done', $generateImages);
            $briefGeneration->fill([
                'status' => GenerationStatus::Completed,
                'output' => $output,
                'cost_usd' => $totalCost,
                'idempotency_key' => $this->releasedIdempotencyKey($briefGeneration),
            ]);
            $briefGeneration->save();

            $project->forceFill(['status' => ProjectStatus::Designing])->save();

            return $briefGeneration;
        } catch (\Throwable $e) {
            $output = $briefGeneration->output ?? [];
            $output['progress'] = $this->progress('failed', $generateImages);
            $briefGeneration->fill([
                'status' => GenerationStatus::Failed,
                'error' => $e->getMessage(),
                'output' => $output,
                'idempotency_key' => $this->releasedIdempotencyKey($briefGeneration),
            ]);
            $briefGeneration->save();

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $brief
     * @param  array<string, array{reference_id: string, score: float}>  $traitMap
     * @param  list<string>  $leaningTraits
     */
    private function buildDirection(
        Project $project,
        Profile $profile,
        Generation $briefGeneration,
        array $brief,
        array $traitMap,
        array $leaningTraits,
        int $index,
        bool $generateImages,
        string $disk,
    ): Generation {
        $result = $this->directions->generate(
            brief: $brief,
            directionIndex: $index + 1,
            leaningTraits: $leaningTraits,
            related: $briefGeneration,
            projectId: $project->id,
        );

        $direction = new Generation([
            'project_id' => $project->id,
            'profile_id' => $profile->id,
            'kind' => GenerationKind::Direction,
            'parent_id' => $briefGeneration->id,
            'status' => GenerationStatus::Processing,
            'reference_ids' => is_array($briefGeneration->reference_ids) ? $briefGeneration->reference_ids : [],
            'trait_map' => [
                'attribution' => 'intended_influence',
                'leaning_traits' => $leaningTraits,
                'traits' => array_intersect_key($traitMap, array_flip($leaningTraits)),
            ],
            'output' => ['title' => 'Direction '.($index + 1), 'leaning_traits' => $leaningTraits],
            'tier' => $result['tier'],
            'model' => $result['model'],
        ]);
        $direction->save();

        $htmlRelative = sprintf('generations/%s/index.html', $direction->id);
        Storage::disk($disk)->put($htmlRelative, $result['html']);
        $direction->html_path = $htmlRelative;

        if ($generateImages) {
            $this->setProgress($briefGeneration, 'images', true);
            $prompts = $this->imagePrompts($brief);
            $this->images->generateForDirection($project, $profile, $direction, $prompts, $direction);
        }

        $this->renderAndCheck($direction, $brief, $leaningTraits, $index, $disk, $project);

        $direction->save();

        return $direction;
    }

    /**
     * @param  array<string, mixed>  $brief
     * @param  list<string>  $leaningTraits
     */
    private function renderAndCheck(Generation $direction, array $brief, array $leaningTraits, int $index, string $disk, Project $project): void
    {
        $referenceIds = is_array($direction->reference_ids) ? $direction->reference_ids : [];
        $htmlAbsolute = Storage::disk($disk)->path((string) $direction->html_path);
        $screenshotDir = Storage::disk($disk)->path(sprintf('generations/%s/screenshots', $direction->id));

        $shots = $this->renderer->render($htmlAbsolute, $screenshotDir);
        $direction->screenshots = [
            'fold' => sprintf('generations/%s/screenshots/fold.png', $direction->id),
            'full' => sprintf('generations/%s/screenshots/full.png', $direction->id),
            'mobile' => sprintf('generations/%s/screenshots/mobile.png', $direction->id),
        ];

        $clone = $this->cloneCheck->check($direction, $shots['fold'], $referenceIds, $direction);

        // Only an explicitly flagged (calibrated breach) check regenerates:
        // incomplete/failed checks have no trustworthy failing reference to
        // move away from and stay blocked for reviewer decision instead.
        if (($clone['status'] ?? null) === 'flagged') {
            $failingId = (string) ($clone['failing_reference_id'] ?? '');
            $failingDesign = $failingId !== '' ? Design::query()->find($failingId) : null;
            $failingName = $failingDesign instanceof Design && $failingDesign->site_name !== null && $failingDesign->site_name !== ''
                ? $failingDesign->site_name
                : ($failingId !== '' ? $failingId : 'a reference');

            $regenerated = $this->directions->generate(
                brief: $brief,
                directionIndex: $index + 1,
                leaningTraits: $leaningTraits,
                avoidReference: $failingName.' ['.$failingId.']',
                related: $direction,
                projectId: $project->id,
            );

            $history = is_array($direction->clone_check) ? $direction->clone_check : [];
            $cloneHistory = is_array($history['history'] ?? null) ? $history['history'] : [];
            $cloneHistory[] = $clone;

            Storage::disk($disk)->put((string) $direction->html_path, $regenerated['html']);
            $shots = $this->renderer->render($htmlAbsolute, $screenshotDir);
            $clone = $this->cloneCheck->check($direction, $shots['fold'], $referenceIds, $direction);
            $clone['regenerated'] = true;
            $clone['history'] = $cloneHistory;
            $clone['regenerated_away_from'] = $failingId !== '' ? $failingId : null;
            $direction->model = $regenerated['model'];
        }

        $direction->clone_check = $clone;
        $direction->status = GenerationStatus::Completed;
    }

    /**
     * @param  array<string, mixed>  $brief
     * @return list<string>
     */
    private function imagePrompts(array $brief): array
    {
        $imagery = (string) ($brief['imagery'] ?? 'editorial web imagery');
        $prompts = [sprintf('Hero image for a web page: %s', $imagery)];

        $sections = is_array($brief['sections'] ?? null) ? $brief['sections'] : [];

        foreach (array_slice($sections, 0, 2) as $section) {
            if (is_array($section) && isset($section['name'])) {
                $prompts[] = sprintf('%s section image: %s. %s', (string) $section['name'], $imagery, (string) ($section['purpose'] ?? ''));
            }
        }

        return $prompts;
    }

    /**
     * @return list<string>
     */
    private function referencePool(Profile $profile): array
    {
        $liked = Swipe::query()
            ->where('session_id', $profile->session_id)
            ->whereIn('verdict', [SwipeVerdict::Like->value, SwipeVerdict::SuperLike->value])
            ->whereNull('undone_at')
            ->whereNotNull('design_id')
            ->pluck('design_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        $excluded = is_array($profile->excluded_design_ids) ? $profile->excluded_design_ids : [];
        $pinned = is_array($profile->pinned_design_ids) ? $profile->pinned_design_ids : [];

        $pool = array_values(array_diff(array_merge($liked, $pinned), $excluded));

        return array_values(array_unique($pool));
    }

    /**
     * @param  list<string>  $selected
     * @param  array<string, mixed>  $items
     * @param  array<string, array{reference_id: string, score: float}>  $traitMap
     * @return list<array<string, mixed>>
     */
    private function referenceSummaries(array $selected, array $items, array $traitMap): array
    {
        $designs = Design::query()
            ->with('currentCapture')
            ->whereIn('id', $selected)
            ->get()
            ->keyBy('id');

        $citedTraits = [];

        foreach ($traitMap as $trait => $entry) {
            $citedTraits[$entry['reference_id']][] = $trait;
        }

        $summaries = [];

        foreach ($selected as $id) {
            $design = $designs->get($id);
            $traits = $citedTraits[$id] ?? [];

            if (! $design instanceof Design) {
                $summaries[] = [
                    'design_id' => $id,
                    'site_name' => null,
                    'url' => null,
                    'description' => null,
                    'measured' => null,
                    'branding' => null,
                    'cited_traits' => $traits,
                    'has_item' => isset($items[$id]),
                ];

                continue;
            }

            $capture = $design->currentCapture;

            $summaries[] = [
                'design_id' => $id,
                'site_name' => $design->site_name,
                'url' => $design->url,
                'description' => $design->headline_summary !== null && $design->headline_summary !== ''
                    ? $design->headline_summary
                    : $design->description,
                'measured' => $capture?->measured,
                'branding' => $capture?->branding,
                'cited_traits' => $traits,
                'has_item' => isset($items[$id]),
            ];
        }

        return $summaries;
    }

    /**
     * @param  array{generate_images?: bool}  $options
     */
    private function effectiveGenerateImages(array $options): bool
    {
        if (! (bool) config('taste.create.images_enabled', false)) {
            return false;
        }

        return (bool) ($options['generate_images'] ?? config('taste.create.generate_images', false));
    }

    private function releasedIdempotencyKey(Generation $generation): ?string
    {
        if ($generation->idempotency_key === null || $generation->idempotency_key === '') {
            return $generation->idempotency_key;
        }

        return 'released:'.$generation->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function progress(string $step, bool $generateImages): array
    {
        $steps = ['queued', 'references', 'brief', 'directions'];

        if ($generateImages) {
            $steps[] = 'images';
        }

        $steps[] = 'clone_check';
        $steps[] = 'done';

        return [
            'step' => $step,
            'steps' => $steps,
            'failed' => $step === 'failed',
            'updated_at' => now()->toIso8601String(),
        ];
    }

    private function setProgress(Generation $briefGeneration, string $step, bool $generateImages): void
    {
        $output = is_array($briefGeneration->output) ? $briefGeneration->output : [];
        $output['progress'] = $this->progress($step, $generateImages);
        $briefGeneration->output = $output;
        $briefGeneration->save();
    }
}
