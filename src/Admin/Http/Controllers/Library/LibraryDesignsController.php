<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers\Library;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\Source;
use App\Models\Taste\Swipe;
use App\Models\Taste\TaxonomyAttribute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use TasteLab\Admin\Permissions;
use TasteLab\Curation\Contracts\CurationActions;
use TasteLab\Library\Services\CoveragePcaService;
use TasteLab\Library\Services\EmbeddingMatrixService;
use TasteLab\Library\Services\TaxonomyQueryService;
use TasteLab\Library\Support\DesignPresenter;

/**
 * Handles the Library Grid, Design Detail, manual attribute overrides,
 * status changes, and bulk/single pipeline re-runs (SPEC §6.9).
 */
final class LibraryDesignsController
{
    public function index(Request $request, TaxonomyQueryService $taxonomy): Response
    {
        $version = $taxonomy->currentVersion();
        $taxonomyAttributes = $taxonomy->attributesForVersion($version);
        $attributesByKey = $taxonomyAttributes->keyBy('key');

        $optionLabels = [];
        foreach ($taxonomyAttributes as $attr) {
            if (is_array($attr->options)) {
                $optionLabels[$attr->key] = $attr->options;
            }
        }

        $search = trim((string) $request->string('q'));
        $status = (string) $request->string('status');
        $sourceId = (string) $request->string('source_id');
        $sourceKind = (string) $request->string('source_kind');
        $industry = (string) $request->string('industry');
        $minQuality = $request->input('min_quality');
        $minFinished = $request->input('min_finished_site');
        $maxObstructed = $request->input('max_obstructed');
        $capturedFrom = (string) $request->string('captured_from');
        $capturedTo = (string) $request->string('captured_to');
        $sort = (string) $request->string('sort', 'newest');
        $defaultPerPage = max(12, (int) config('taste.curation.library_per_page', 24));
        $perPage = max(12, min(96, (int) $request->integer('per_page', $defaultPerPage)));

        /** @var mixed $rawAttrFilters */
        $rawAttrFilters = $request->input('attrs', []);
        $normalizedAttrFilters = [];

        $query = Design::query()
            ->with([
                'source',
                'currentCapture',
                'attributes' => static function ($rel) use ($version): void {
                    $rel->where('taxonomy_version', $version)
                        ->whereIn('attribute_key', ['visual_style', 'layout', 'color_mode', 'density', 'industry']);
                },
            ])
            ->withExists([
                'attributes as has_manual_overrides' => static function ($rel) use ($version): void {
                    $rel->where('taxonomy_version', $version)
                        ->where('source', AttributeSource::Manual->value);
                },
            ]);

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(static function (Builder $q) use ($like): void {
                $q->where('taste_designs.site_name', 'like', $like)
                    ->orWhere('taste_designs.url', 'like', $like)
                    ->orWhere('taste_designs.headline_summary', 'like', $like)
                    ->orWhere('taste_designs.description', 'like', $like);
            });
        }

        if ($status !== '' && $status !== 'all' && DesignStatus::tryFrom($status) !== null) {
            $query->where('taste_designs.status', $status);
        }

        if ($sourceId !== '') {
            $query->where('taste_designs.source_id', $sourceId);
        }

        if ($sourceKind !== '' && SourceKind::tryFrom($sourceKind) !== null) {
            $query->where('taste_designs.source_kind', $sourceKind);
        }

        if ($industry !== '') {
            $industryAttr = $attributesByKey->get('industry');
            if ($industryAttr !== null) {
                $query->where(function (Builder $q) use ($taxonomy, $industryAttr, $industry, $version): void {
                    $q->where('taste_designs.industry', $industry)
                        ->orWhere(function (Builder $sub) use ($taxonomy, $industryAttr, $industry, $version): void {
                            $taxonomy->applyAttributeFilter($sub, $industryAttr, ['value' => $industry], $version);
                        });
                });
            } else {
                $query->where('taste_designs.industry', $industry);
            }
        }

        if ($minQuality !== null && $minQuality !== '' && is_numeric($minQuality)) {
            $this->applyMinQualityFilter($query, 'is_high_quality', (float) $minQuality);
        }

        if ($minFinished !== null && $minFinished !== '' && is_numeric($minFinished)) {
            $this->applyMinQualityFilter($query, 'is_finished_site', (float) $minFinished);
        }

        if ($maxObstructed !== null && $maxObstructed !== '' && is_numeric($maxObstructed)) {
            $this->applyMaxObstructedFilter($query, (float) $maxObstructed);
        }

        if ($capturedFrom !== '') {
            $query->whereHas('currentCapture', static function (Builder $q) use ($capturedFrom): void {
                $q->whereDate('captured_at', '>=', $capturedFrom);
            });
        }

        if ($capturedTo !== '') {
            $query->whereHas('currentCapture', static function (Builder $q) use ($capturedTo): void {
                $q->whereDate('captured_at', '<=', $capturedTo);
            });
        }

        if (is_array($rawAttrFilters)) {
            foreach ($rawAttrFilters as $attrKey => $filterConfig) {
                if (! is_string($attrKey) || ! is_array($filterConfig)) {
                    continue;
                }

                $attrDef = $attributesByKey->get($attrKey);
                if (! $attrDef instanceof TaxonomyAttribute) {
                    continue;
                }

                $taxonomy->applyAttributeFilter($query, $attrDef, $filterConfig, $version);
                $normalizedAttrFilters[$attrKey] = $filterConfig;
            }
        }

        match ($sort) {
            'oldest' => $query->orderBy('taste_designs.created_at')->orderBy('taste_designs.id'),
            'site_name_asc' => $query->orderBy('taste_designs.site_name')->orderBy('taste_designs.id'),
            'quality_desc' => $this->applyQualitySort($query)
                ->orderByDesc('taste_designs.created_at')
                ->orderByDesc('taste_designs.id'),
            'captured_desc' => $query
                ->leftJoin('taste_design_captures as sort_cap', 'sort_cap.id', '=', 'taste_designs.current_capture_id')
                ->select('taste_designs.*')
                ->orderByRaw('COALESCE(sort_cap.captured_at, taste_designs.created_at) DESC')
                ->orderByDesc('taste_designs.id'),
            default => $query->orderByDesc('taste_designs.created_at')->orderByDesc('taste_designs.id'),
        };

        $paginated = $query->paginate($perPage)->withQueryString();
        $paginated->through(
            static fn (Design $design): array => DesignPresenter::toCard($design, $version, $optionLabels),
        );

        return Inertia::render('Taste/Library/Index', [
            'designs' => $paginated,
            'filters' => [
                'q' => $search,
                'status' => $status !== '' ? $status : 'all',
                'source_id' => $sourceId,
                'source_kind' => $sourceKind,
                'industry' => $industry,
                'min_quality' => is_numeric($minQuality) ? (string) $minQuality : '',
                'min_finished_site' => is_numeric($minFinished) ? (string) $minFinished : '',
                'max_obstructed' => is_numeric($maxObstructed) ? (string) $maxObstructed : '',
                'captured_from' => $capturedFrom,
                'captured_to' => $capturedTo,
                'sort' => $sort,
                'per_page' => $perPage,
                'attrs' => $normalizedAttrFilters,
            ],
            'taxonomyVersion' => $version,
            'taxonomyAttributes' => $taxonomyAttributes->map(static fn (TaxonomyAttribute $a): array => [
                'key' => $a->key,
                'label' => $a->label,
                'group' => $a->group,
                'kind' => $a->kind->value,
                'options' => $a->options,
                'scale' => $a->scale,
                'core' => $a->core,
            ])->values()->all(),
            'sources' => Source::query()->orderBy('name')->get(['id', 'name', 'kind'])->map(static fn (Source $s): array => [
                'id' => $s->id,
                'name' => $s->name,
                'kind' => $s->kind->value,
            ])->values()->all(),
            'statuses' => DesignPresenter::statusOptions(),
            'sourceKinds' => DesignPresenter::sourceKindOptions(),
            'canManage' => $request->user()?->can(Permissions::LIBRARY_MANAGE) ?? false,
            'curationSteps' => CurationActions::VALID_STEPS,
        ]);
    }

    public function show(
        Request $request,
        Design $design,
        TaxonomyQueryService $taxonomy,
        EmbeddingMatrixService $matrix,
    ): Response {
        $version = $taxonomy->currentVersion();
        $taxonomyAttributes = $taxonomy->attributesForVersion($version);

        $design->load([
            'source',
            'duplicateOf',
            'currentCapture',
            'captures' => static fn ($q) => $q->orderByDesc('captured_at')->orderByDesc('created_at'),
            'attributes' => static fn ($q) => $q->where('taxonomy_version', $version),
        ]);

        $effectiveAttributes = $taxonomy->resolveEffectiveAttributes($design, $taxonomyAttributes, $version);

        $similarDesigns = array_map(
            static fn (array $item): array => [
                'id' => $item['design']->id,
                'site_name' => $item['design']->site_name ?? $item['design']->url,
                'url' => $item['design']->url,
                'status' => $item['design']->status->value,
                'similarity' => $item['similarity'],
                'similarity_kind' => $item['similarity_kind'],
                'thumb_url' => DesignPresenter::captureUrl($item['design']->currentCapture?->id, 'thumb'),
                'bg_color' => DesignPresenter::backgroundHex($item['design']->currentCapture),
            ],
            $matrix->similarTo($design),
        );

        $swipeStats = $this->buildSwipeStats($design);

        $captureHistory = $design->captures->map(static fn (DesignCapture $capture): array => [
            'id' => $capture->id,
            'is_current' => $capture->id === $design->current_capture_id,
            'captured_at' => $capture->captured_at?->toIso8601String(),
            'full_truncated' => $capture->full_truncated,
            'fold_url' => DesignPresenter::captureUrl($capture->id, 'fold'),
            'full_url' => DesignPresenter::captureUrl($capture->id, 'full'),
            'mobile_url' => DesignPresenter::captureUrl($capture->id, 'mobile'),
            'thumb_url' => DesignPresenter::captureUrl($capture->id, 'thumb'),
            'branding' => $capture->branding,
            'measured' => $capture->measured,
            'firecrawl_meta' => $capture->firecrawl_meta,
        ])->values()->all();

        $currentCapture = $design->currentCapture;

        return Inertia::render('Taste/Library/Show', [
            'design' => [
                'id' => $design->id,
                'url' => $design->url,
                'site_name' => $design->site_name ?? (string) (parse_url($design->url, PHP_URL_HOST) ?? $design->url),
                'status' => $design->status->value,
                'source' => $design->source !== null ? [
                    'id' => $design->source->id,
                    'name' => $design->source->name,
                    'kind' => $design->source->kind->value,
                ] : null,
                'source_kind' => $design->source_kind?->value,
                'duplicate_of' => $design->duplicateOf !== null ? [
                    'id' => $design->duplicateOf->id,
                    'site_name' => $design->duplicateOf->site_name ?? $design->duplicateOf->url,
                    'url' => $design->duplicateOf->url,
                ] : null,
                'headline_summary' => $design->headline_summary,
                'description' => $design->description,
                'quality' => $design->quality,
                'industry' => $design->industry,
                'notes' => $design->notes,
                'created_at' => $design->created_at?->toIso8601String(),
                'updated_at' => $design->updated_at?->toIso8601String(),
                'screenshots' => [
                    'fold' => DesignPresenter::captureUrl($currentCapture?->id, 'fold'),
                    'full' => DesignPresenter::captureUrl($currentCapture?->id, 'full'),
                    'mobile' => DesignPresenter::captureUrl($currentCapture?->id, 'mobile'),
                    'thumb' => DesignPresenter::captureUrl($currentCapture?->id, 'thumb'),
                    'full_truncated' => $currentCapture !== null ? $currentCapture->full_truncated : false,
                    'captured_at' => $currentCapture?->captured_at?->toIso8601String(),
                    'bg_color' => DesignPresenter::backgroundHex($currentCapture),
                ],
                'branding' => $currentCapture?->branding,
            ],
            'taxonomyVersion' => $version,
            'attributes' => $effectiveAttributes,
            'similarDesigns' => $similarDesigns,
            'swipeStats' => $swipeStats,
            'captureHistory' => $captureHistory,
            'qualityThresholds' => config('taste.curation.quality_thresholds'),
            'statuses' => DesignPresenter::statusOptions(),
            'curationSteps' => CurationActions::VALID_STEPS,
            'canManage' => $request->user()?->can(Permissions::LIBRARY_MANAGE) ?? false,
        ]);
    }

    public function updateStatus(Request $request, Design $design): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::enum(DesignStatus::class)],
            'duplicate_of_id' => ['nullable', 'string', Rule::exists('taste_designs', 'id')],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $newStatus = DesignStatus::from((string) $validated['status']);
        $duplicateOfId = $validated['duplicate_of_id'] ?? null;

        if ($newStatus === DesignStatus::Duplicate) {
            if ($duplicateOfId === null || $duplicateOfId === '') {
                throw ValidationException::withMessages([
                    'duplicate_of_id' => 'Please select the original design when marking a duplicate.',
                ]);
            }
            if ($duplicateOfId === $design->id) {
                throw ValidationException::withMessages([
                    'duplicate_of_id' => 'A design cannot be marked as a duplicate of itself.',
                ]);
            }
        } else {
            $duplicateOfId = null;
        }

        $design->update([
            'status' => $newStatus,
            'duplicate_of_id' => $duplicateOfId,
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $design->notes,
        ]);

        return back()->with('success', "Design status updated to {$newStatus->value}.");
    }

    public function upsertOverride(
        Request $request,
        Design $design,
        TaxonomyQueryService $taxonomy,
        CoveragePcaService $pcaService,
    ): RedirectResponse {
        $version = $taxonomy->currentVersion();

        $validated = $request->validate([
            'attribute_key' => ['required', 'string', 'max:64'],
            'value' => ['required'],
        ]);

        /** @var TaxonomyAttribute|null $definition */
        $definition = TaxonomyAttribute::query()
            ->forVersion($version)
            ->where('key', (string) $validated['attribute_key'])
            ->first();

        if ($definition === null) {
            throw ValidationException::withMessages([
                'attribute_key' => 'Unknown taxonomy attribute for the current version.',
            ]);
        }

        [$storedValue, $distribution, $confidence] = $this->normalizeManualValue($definition, $validated['value']);

        DesignAttribute::query()->updateOrCreate(
            [
                'design_id' => $design->id,
                'attribute_key' => $definition->key,
                'taxonomy_version' => $version,
                'source' => AttributeSource::Manual->value,
            ],
            [
                'capture_id' => $design->current_capture_id,
                'distribution' => $distribution,
                'value' => $storedValue,
                'confidence' => $confidence,
                'model' => null,
            ],
        );

        if ($definition->key === 'industry') {
            $design->update(['industry' => $storedValue]);
        }

        if ($definition->key === 'visual_style') {
            $pcaService->invalidate();
        }

        return back()->with('success', "Manual override saved for {$definition->label}.");
    }

    public function destroyOverride(
        Design $design,
        string $attributeKey,
        TaxonomyQueryService $taxonomy,
        CoveragePcaService $pcaService,
    ): RedirectResponse {
        $version = $taxonomy->currentVersion();

        DesignAttribute::query()
            ->where('design_id', $design->id)
            ->where('attribute_key', $attributeKey)
            ->where('taxonomy_version', $version)
            ->where('source', AttributeSource::Manual->value)
            ->delete();

        if ($attributeKey === 'visual_style') {
            $pcaService->invalidate();
        }

        return back()->with('success', "Manual override cleared for {$attributeKey}.");
    }

    public function rerun(Request $request, Design $design, CurationActions $curation): RedirectResponse
    {
        $validated = $request->validate([
            'step' => ['required', 'string', Rule::in(CurationActions::VALID_STEPS)],
        ]);

        $step = (string) $validated['step'];
        $curation->rerunStep([$design->id], $step);

        return back()->with('success', "Pipeline step '{$step}' dispatched for {$design->site_name}.");
    }

    public function bulkStatus(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'design_ids' => ['required', 'array', 'min:1', 'max:500'],
            'design_ids.*' => ['required', 'string', Rule::exists('taste_designs', 'id')],
            'status' => ['required', 'string', Rule::enum(DesignStatus::class)],
        ]);

        $newStatus = DesignStatus::from((string) $validated['status']);
        /** @var list<string> $designIds */
        $designIds = array_values(array_unique($validated['design_ids']));

        DB::transaction(static function () use ($designIds, $newStatus): void {
            $payload = ['status' => $newStatus->value];
            if ($newStatus !== DesignStatus::Duplicate) {
                $payload['duplicate_of_id'] = null;
            }

            Design::query()->whereIn('id', $designIds)->update($payload);
        });

        $count = count($designIds);

        return back()->with('success', "Updated {$count} design(s) to {$newStatus->value}.");
    }

    public function bulkRerun(Request $request, CurationActions $curation): RedirectResponse
    {
        $validated = $request->validate([
            'design_ids' => ['required', 'array', 'min:1', 'max:500'],
            'design_ids.*' => ['required', 'string', Rule::exists('taste_designs', 'id')],
            'step' => ['required', 'string', Rule::in(CurationActions::VALID_STEPS)],
        ]);

        /** @var list<string> $designIds */
        $designIds = array_values(array_unique($validated['design_ids']));
        $step = (string) $validated['step'];

        $curation->rerunStep($designIds, $step);

        $count = count($designIds);

        return back()->with('success', "Dispatched '{$step}' step for {$count} design(s).");
    }

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->string('q'));
        $exclude = (string) $request->string('exclude');

        $query = Design::query()
            ->with('currentCapture')
            ->when($exclude !== '', static fn (Builder $builder) => $builder->where('id', '!=', $exclude))
            ->when($q !== '', static function (Builder $builder) use ($q): void {
                $like = '%'.addcslashes($q, '%_\\').'%';
                $builder->where(static function (Builder $sub) use ($like): void {
                    $sub->where('site_name', 'like', $like)
                        ->orWhere('url', 'like', $like);
                });
            })
            ->orderByDesc('created_at')
            ->limit(15)
            ->get();

        return response()->json([
            'data' => $query->map(static fn (Design $d): array => [
                'id' => $d->id,
                'site_name' => $d->site_name ?? $d->url,
                'url' => $d->url,
                'status' => $d->status->value,
                'thumb_url' => DesignPresenter::captureUrl($d->currentCapture?->id, 'thumb'),
            ])->values()->all(),
        ]);
    }

    /**
     * @return array{0: string, 1: array<array-key, float>|null, 2: float}
     */
    private function normalizeManualValue(TaxonomyAttribute $definition, mixed $rawValue): array
    {
        if ($definition->kind === AttributeKind::Choice) {
            $value = is_string($rawValue) ? trim($rawValue) : '';
            $options = $definition->options ?? [];

            if ($value === '' || ! array_key_exists($value, $options)) {
                throw ValidationException::withMessages([
                    'value' => "Invalid option '{$value}' for {$definition->label}.",
                ]);
            }

            $distribution = [];
            foreach (array_keys($options) as $optKey) {
                $distribution[(string) $optKey] = $optKey === $value ? 1.0 : 0.0;
            }

            return [$value, $distribution, 1.0];
        }

        if ($definition->kind === AttributeKind::Score) {
            if (! is_numeric($rawValue)) {
                throw ValidationException::withMessages([
                    'value' => "Score for {$definition->label} must be numeric.",
                ]);
            }

            $min = (int) ($definition->scale['min'] ?? 1);
            $max = (int) ($definition->scale['max'] ?? 5);
            $score = (float) $rawValue;

            if ($score < $min || $score > $max) {
                throw ValidationException::withMessages([
                    'value' => "Score for {$definition->label} must be between {$min} and {$max}.",
                ]);
            }

            $nearest = (int) round($score);
            $distribution = [];
            for ($lvl = $min; $lvl <= $max; $lvl++) {
                $distribution[(string) $lvl] = $lvl === $nearest ? 1.0 : 0.0;
            }

            return [number_format($score, 2, '.', ''), $distribution, 1.0];
        }

        if ($definition->kind === AttributeKind::Tag) {
            $prob = match (true) {
                is_bool($rawValue) => $rawValue ? 1.0 : 0.0,
                is_string($rawValue) && in_array(strtolower($rawValue), ['true', 'yes', '1'], true) => 1.0,
                is_string($rawValue) && in_array(strtolower($rawValue), ['false', 'no', '0'], true) => 0.0,
                is_numeric($rawValue) => max(0.0, min(1.0, (float) $rawValue)),
                default => throw ValidationException::withMessages([
                    'value' => "Tag value for {$definition->label} must be yes/no or a 0..1 probability.",
                ]),
            };

            return [
                number_format($prob, 2, '.', ''),
                ['yes' => round($prob, 4), 'no' => round(1.0 - $prob, 4)],
                max($prob, 1.0 - $prob),
            ];
        }

        if (! is_numeric($rawValue)) {
            throw ValidationException::withMessages([
                'value' => "Measured value for {$definition->label} must be numeric.",
            ]);
        }

        return [(string) $rawValue, null, 1.0];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSwipeStats(Design $design): array
    {
        $swipes = Swipe::query()
            ->with(['session.project'])
            ->where('design_id', $design->id)
            ->whereNull('undone_at')
            ->orderByDesc('created_at')
            ->get();

        $verdictCounts = [
            'like' => 0,
            'super_like' => 0,
            'dislike' => 0,
            'skip' => 0,
        ];

        $projectIds = [];
        $dwellSum = 0;
        $dwellCount = 0;
        $chipCounts = [];
        $recent = [];

        foreach ($swipes as $swipe) {
            $verdictKey = $swipe->verdict->value;
            if (array_key_exists($verdictKey, $verdictCounts)) {
                $verdictCounts[$verdictKey]++;
            }

            $project = $swipe->session?->project;
            if ($project !== null) {
                $projectIds[$project->id] = true;
            }

            if ($swipe->dwell_ms !== null) {
                $dwellSum += $swipe->dwell_ms;
                $dwellCount++;
            }

            foreach ($swipe->chips ?? [] as $chip) {
                $chipCounts[$chip] = ($chipCounts[$chip] ?? 0) + 1;
            }

            if (count($recent) < 20) {
                $recent[] = [
                    'id' => $swipe->id,
                    'project_id' => $project?->id,
                    'project_name' => $project !== null ? $project->name : 'Archived / Deleted project',
                    'verdict' => $verdictKey,
                    'chips' => $swipe->chips ?? [],
                    'comment' => $swipe->comment,
                    'dwell_ms' => $swipe->dwell_ms,
                    'created_at' => $swipe->created_at?->toIso8601String(),
                ];
            }
        }

        arsort($chipCounts, SORT_NUMERIC);
        $topChips = [];
        foreach (array_slice($chipCounts, 0, 8, true) as $chip => $count) {
            $topChips[] = ['chip' => $chip, 'count' => $count];
        }

        return [
            'total_swipes' => $swipes->count(),
            'project_count' => count($projectIds),
            'verdict_counts' => $verdictCounts,
            'avg_dwell_ms' => $dwellCount > 0 ? (int) round($dwellSum / $dwellCount) : null,
            'top_chips' => $topChips,
            'recent_swipes' => $recent,
        ];
    }

    /**
     * @param  Builder<Design>  $query
     * @param  'is_high_quality'|'is_finished_site'  $field
     */
    private function applyMinQualityFilter(Builder $query, string $field, float $value): void
    {
        $isMysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        match ([$field, $isMysql]) {
            ['is_high_quality', true] => $query->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(taste_designs.quality, '$.is_high_quality')) AS DECIMAL(8,4)) >= ?", [$value]),
            ['is_high_quality', false] => $query->whereRaw("CAST(json_extract(taste_designs.quality, '$.is_high_quality') AS REAL) >= ?", [$value]),
            ['is_finished_site', true] => $query->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(taste_designs.quality, '$.is_finished_site')) AS DECIMAL(8,4)) >= ?", [$value]),
            ['is_finished_site', false] => $query->whereRaw("CAST(json_extract(taste_designs.quality, '$.is_finished_site') AS REAL) >= ?", [$value]),
        };
    }

    /**
     * @param  Builder<Design>  $query
     */
    private function applyMaxObstructedFilter(Builder $query, float $value): void
    {
        $isMysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        $query->whereRaw(
            $isMysql
                ? "CAST(JSON_UNQUOTE(JSON_EXTRACT(taste_designs.quality, '$.obstructed')) AS DECIMAL(8,4)) <= ?"
                : "CAST(json_extract(taste_designs.quality, '$.obstructed') AS REAL) <= ?",
            [$value],
        );
    }

    /**
     * @param  Builder<Design>  $query
     * @return Builder<Design>
     */
    private function applyQualitySort(Builder $query): Builder
    {
        return match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => $query->orderByRaw("COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(taste_designs.quality, '$.is_high_quality')) AS DECIMAL(8,4)), -1) DESC"),
            default => $query->orderByRaw("COALESCE(CAST(json_extract(taste_designs.quality, '$.is_high_quality') AS REAL), -1) DESC"),
        };
    }
}
