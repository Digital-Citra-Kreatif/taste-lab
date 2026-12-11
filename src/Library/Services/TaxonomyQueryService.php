<?php

declare(strict_types=1);

namespace TasteLab\Library\Services;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\Source;
use App\Models\Taste\TaxonomyAttribute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Shared query and coverage aggregation helpers for taxonomy attributes.
 */
final class TaxonomyQueryService
{
    public function currentVersion(): int
    {
        $max = TaxonomyAttribute::query()->max('version');

        return $max !== null ? (int) $max : 1;
    }

    /**
     * @return list<int>
     */
    public function availableVersions(): array
    {
        /** @var list<int> $versions */
        $versions = TaxonomyAttribute::query()
            ->distinct()
            ->orderByDesc('version')
            ->pluck('version')
            ->map(static fn (mixed $v): int => (int) $v)
            ->values()
            ->all();

        return $versions;
    }

    /**
     * @return Collection<int, TaxonomyAttribute>
     */
    public function attributesForVersion(?int $version = null): Collection
    {
        $targetVersion = $version ?? $this->currentVersion();

        return TaxonomyAttribute::query()
            ->forVersion($targetVersion)
            ->ordered()
            ->get();
    }

    /**
     * Resolve effective attributes for a single design (manual overrides win over AI/measured).
     *
     * @param  Collection<int, TaxonomyAttribute>  $taxonomyAttributes
     * @return list<array<string, mixed>>
     */
    public function resolveEffectiveAttributes(Design $design, Collection $taxonomyAttributes, int $version): array
    {
        /** @var array<string, array<string, DesignAttribute>> $byKeyAndSource */
        $byKeyAndSource = [];

        foreach ($design->attributes as $attr) {
            if ($attr->taxonomy_version !== $version) {
                continue;
            }

            $byKeyAndSource[$attr->attribute_key][$attr->source->value] = $attr;
        }

        $resolved = [];

        foreach ($taxonomyAttributes as $definition) {
            $rows = $byKeyAndSource[$definition->key] ?? [];
            $manual = $rows[AttributeSource::Manual->value] ?? null;
            $ai = $rows[AttributeSource::Ai->value] ?? null;
            $measured = $rows[AttributeSource::Measured->value] ?? null;

            $base = $definition->kind === AttributeKind::Measured ? $measured : $ai;
            $effective = $manual ?? $base;

            $resolved[] = [
                'key' => $definition->key,
                'label' => $definition->label,
                'group' => $definition->group,
                'kind' => $definition->kind->value,
                'options' => $definition->options,
                'scale' => $definition->scale,
                'core' => $definition->core,
                'in_preference_model' => $definition->in_preference_model,
                'effective_source' => $effective !== null ? $effective->source->value : 'none',
                'effective_value' => $effective?->value,
                'effective_distribution' => $effective?->distribution,
                'effective_confidence' => $effective?->confidence,
                'has_override' => $manual !== null,
                'manual' => $manual !== null ? [
                    'value' => $manual->value,
                    'distribution' => $manual->distribution,
                    'updated_at' => $manual->updated_at?->toIso8601String(),
                ] : null,
                'ai' => $ai !== null ? [
                    'value' => $ai->value,
                    'distribution' => $ai->distribution,
                    'confidence' => $ai->confidence,
                    'model' => $ai->model,
                ] : null,
                'measured' => $measured !== null ? [
                    'value' => $measured->value,
                ] : null,
            ];
        }

        return $resolved;
    }

    /**
     * Apply a single attribute filter where manual overrides win over AI/measured.
     *
     * @param  Builder<Design>  $query
     * @param  array<string, mixed>  $filter
     */
    public function applyAttributeFilter(Builder $query, TaxonomyAttribute $attribute, array $filter, int $version): void
    {
        $key = $attribute->key;
        $baseSource = $attribute->kind === AttributeKind::Measured
            ? AttributeSource::Measured->value
            : AttributeSource::Ai->value;

        $conditionBuilder = match ($attribute->kind) {
            AttributeKind::Choice => $this->buildChoiceCondition($filter),
            AttributeKind::Score, AttributeKind::Measured => $this->buildRangeCondition($filter),
            AttributeKind::Tag => $this->buildTagThresholdCondition($filter),
        };

        if ($conditionBuilder === null) {
            return;
        }

        $query->where(function (Builder $outer) use ($key, $version, $baseSource, $conditionBuilder): void {
            $outer
                ->whereExists(function (QueryBuilder $sub) use ($key, $version, $conditionBuilder): void {
                    $sub->selectRaw('1')
                        ->from('taste_design_attributes as ov')
                        ->whereColumn('ov.design_id', 'taste_designs.id')
                        ->where('ov.attribute_key', $key)
                        ->where('ov.taxonomy_version', $version)
                        ->where('ov.source', AttributeSource::Manual->value);
                    $conditionBuilder($sub, 'ov');
                })
                ->orWhere(function (Builder $fallback) use ($key, $version, $baseSource, $conditionBuilder): void {
                    $fallback
                        ->whereNotExists(function (QueryBuilder $noOv) use ($key, $version): void {
                            $noOv->selectRaw('1')
                                ->from('taste_design_attributes as ov2')
                                ->whereColumn('ov2.design_id', 'taste_designs.id')
                                ->where('ov2.attribute_key', $key)
                                ->where('ov2.taxonomy_version', $version)
                                ->where('ov2.source', AttributeSource::Manual->value);
                        })
                        ->whereExists(function (QueryBuilder $sub) use ($key, $version, $baseSource, $conditionBuilder): void {
                            $sub->selectRaw('1')
                                ->from('taste_design_attributes as base_attr')
                                ->whereColumn('base_attr.design_id', 'taste_designs.id')
                                ->where('base_attr.attribute_key', $key)
                                ->where('base_attr.taxonomy_version', $version)
                                ->where('base_attr.source', $baseSource);
                            $conditionBuilder($sub, 'base_attr');
                        });
                });
        });
    }

    /**
     * Build the coverage dashboard report per SPEC §6.8.
     *
     * @return array<string, mixed>
     */
    public function coverageReport(?int $version = null): array
    {
        $targetVersion = $version ?? $this->currentVersion();
        $attributes = $this->attributesForVersion($targetVersion);

        $statusCountsRaw = Design::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->all();

        $statusCounts = [];
        $totalDesigns = 0;
        foreach (DesignStatus::cases() as $case) {
            $count = (int) ($statusCountsRaw[$case->value] ?? 0);
            $statusCounts[$case->value] = $count;
            $totalDesigns += $count;
        }
        $publishedTotal = $statusCounts[DesignStatus::Published->value];

        $publishedDesigns = DB::table('taste_designs')
            ->whereNull('deleted_at')
            ->where('status', DesignStatus::Published->value)
            ->get(['id', 'industry', 'source_id']);

        $publishedIds = $publishedDesigns->pluck('id')->all();

        $coreAttributes = $attributes->filter(static fn (TaxonomyAttribute $a): bool => $a->core)->values();
        $industryAttribute = $attributes->firstWhere('key', 'industry');

        $relevantKeys = $coreAttributes->pluck('key')->all();
        if ($industryAttribute !== null) {
            $relevantKeys[] = 'industry';
        }
        $relevantKeys = array_values(array_unique($relevantKeys));

        /** @var array<string, array<string, array{value: string|null, distribution: array<string, float|int>|null}>> $effectiveByKey */
        $effectiveByKey = [];

        if ($publishedIds !== [] && $relevantKeys !== []) {
            $attrRows = DB::table('taste_design_attributes')
                ->whereIn('design_id', $publishedIds)
                ->whereIn('attribute_key', $relevantKeys)
                ->where('taxonomy_version', $targetVersion)
                ->whereIn('source', [AttributeSource::Manual->value, AttributeSource::Ai->value])
                ->get(['design_id', 'attribute_key', 'source', 'value', 'distribution']);

            $grouped = [];
            foreach ($attrRows as $row) {
                $grouped[(string) $row->attribute_key][(string) $row->design_id][(string) $row->source] = $row;
            }

            foreach ($grouped as $attrKey => $byDesign) {
                foreach ($byDesign as $designId => $bySource) {
                    $chosen = $bySource[AttributeSource::Manual->value] ?? $bySource[AttributeSource::Ai->value] ?? null;
                    if ($chosen === null) {
                        continue;
                    }

                    $decodedDist = null;
                    if (is_string($chosen->distribution) && $chosen->distribution !== '') {
                        $decoded = json_decode($chosen->distribution, true);
                        if (is_array($decoded)) {
                            $decodedDist = $decoded;
                        }
                    }

                    $effectiveByKey[$attrKey][$designId] = [
                        'value' => $chosen->value !== null ? (string) $chosen->value : null,
                        'distribution' => $decodedDist,
                    ];
                }
            }
        }

        $visualStyleTarget = max(1, (int) config('taste.curation.min_designs_per_visual_style', 60));
        $coreOptionTarget = max(1, (int) config('taste.curation.coverage_targets.core_option', 60));
        $industryTarget = max(1, (int) config('taste.curation.coverage_targets.industry', 30));
        $sourceTarget = max(1, (int) config('taste.curation.coverage_targets.source', 20));

        $coreSections = [];
        foreach ($coreAttributes as $attr) {
            $target = $attr->key === 'visual_style' ? $visualStyleTarget : $coreOptionTarget;
            $attrData = $effectiveByKey[$attr->key] ?? [];
            $rows = [];

            if ($attr->kind === AttributeKind::Choice) {
                $options = $attr->options ?? [];
                $topCounts = array_fill_keys(array_keys($options), 0);
                $expectedCounts = array_fill_keys(array_keys($options), 0.0);

                foreach ($attrData as $entry) {
                    $val = $entry['value'];
                    if ($val !== null && array_key_exists($val, $topCounts)) {
                        $topCounts[$val]++;
                    }

                    if (is_array($entry['distribution'])) {
                        foreach ($entry['distribution'] as $optKey => $prob) {
                            if (array_key_exists((string) $optKey, $expectedCounts)) {
                                $expectedCounts[(string) $optKey] += (float) $prob;
                            }
                        }
                    } elseif ($val !== null && array_key_exists($val, $expectedCounts)) {
                        $expectedCounts[$val] += 1.0;
                    }
                }

                foreach ($options as $optKey => $optLabel) {
                    $top = $topCounts[$optKey];
                    $expected = round($expectedCounts[$optKey], 1);
                    $rows[] = [
                        'option' => (string) $optKey,
                        'label' => (string) $optLabel,
                        'top_count' => $top,
                        'expected_count' => $expected,
                        'target' => $target,
                        'is_gap' => $top < $target,
                        'deficit' => max(0, $target - $top),
                    ];
                }
            } elseif ($attr->kind === AttributeKind::Score) {
                $minLevel = (int) ($attr->scale['min'] ?? 1);
                $maxLevel = (int) ($attr->scale['max'] ?? 5);
                /** @var array<array-key, string> $labels */
                $labels = is_array($attr->scale['labels'] ?? null) ? $attr->scale['labels'] : [];

                $topCounts = [];
                $expectedCounts = [];
                for ($lvl = $minLevel; $lvl <= $maxLevel; $lvl++) {
                    $topCounts[(string) $lvl] = 0;
                    $expectedCounts[(string) $lvl] = 0.0;
                }

                foreach ($attrData as $entry) {
                    $dist = $entry['distribution'];
                    $topLevel = null;

                    if (is_array($dist) && $dist !== []) {
                        $bestProb = -1.0;
                        foreach ($dist as $lvlKey => $prob) {
                            $lvlStr = (string) $lvlKey;
                            if (! array_key_exists($lvlStr, $expectedCounts)) {
                                continue;
                            }
                            $p = (float) $prob;
                            $expectedCounts[$lvlStr] += $p;
                            if ($p > $bestProb) {
                                $bestProb = $p;
                                $topLevel = $lvlStr;
                            }
                        }
                    } elseif ($entry['value'] !== null && is_numeric($entry['value'])) {
                        $rounded = (string) max($minLevel, min($maxLevel, (int) round((float) $entry['value'])));
                        $topLevel = $rounded;
                        if (array_key_exists($rounded, $expectedCounts)) {
                            $expectedCounts[$rounded] += 1.0;
                        }
                    }

                    if ($topLevel !== null && array_key_exists($topLevel, $topCounts)) {
                        $topCounts[$topLevel]++;
                    }
                }

                for ($lvl = $minLevel; $lvl <= $maxLevel; $lvl++) {
                    $lvlKey = (string) $lvl;
                    $top = $topCounts[$lvlKey];
                    $rows[] = [
                        'option' => $lvlKey,
                        'label' => $labels[$lvl] ?? $labels[$lvlKey] ?? "Level {$lvlKey}",
                        'top_count' => $top,
                        'expected_count' => round($expectedCounts[$lvlKey], 1),
                        'target' => $target,
                        'is_gap' => $top < $target,
                        'deficit' => max(0, $target - $top),
                    ];
                }
            }

            $gapCount = count(array_filter($rows, static fn (array $r): bool => $r['is_gap']));

            $coreSections[] = [
                'key' => $attr->key,
                'label' => $attr->label,
                'group' => $attr->group,
                'kind' => $attr->kind->value,
                'target' => $target,
                'gap_count' => $gapCount,
                'options' => $rows,
            ];
        }

        // Industry coverage: combine effective `industry` attribute with `taste_designs.industry` fallback.
        $industryOptions = $industryAttribute !== null ? ($industryAttribute->options ?? []) : [];
        $industryTopCounts = array_fill_keys(array_keys($industryOptions), 0);
        $industryExpectedCounts = array_fill_keys(array_keys($industryOptions), 0.0);
        $industryEffective = $effectiveByKey['industry'] ?? [];

        foreach ($publishedDesigns as $designRow) {
            $designId = (string) $designRow->id;
            $entry = $industryEffective[$designId] ?? null;

            if ($entry !== null) {
                $val = $entry['value'];
                if ($val !== null && array_key_exists($val, $industryTopCounts)) {
                    $industryTopCounts[$val]++;
                }
                if (is_array($entry['distribution'])) {
                    foreach ($entry['distribution'] as $optKey => $prob) {
                        if (array_key_exists((string) $optKey, $industryExpectedCounts)) {
                            $industryExpectedCounts[(string) $optKey] += (float) $prob;
                        }
                    }
                } elseif ($val !== null && array_key_exists($val, $industryExpectedCounts)) {
                    $industryExpectedCounts[$val] += 1.0;
                }
            } elseif ($designRow->industry !== null && array_key_exists((string) $designRow->industry, $industryTopCounts)) {
                $ind = (string) $designRow->industry;
                $industryTopCounts[$ind]++;
                $industryExpectedCounts[$ind] += 1.0;
            }
        }

        $industryRows = [];
        foreach ($industryOptions as $optKey => $optLabel) {
            $top = $industryTopCounts[$optKey];
            $industryRows[] = [
                'option' => (string) $optKey,
                'label' => (string) $optLabel,
                'top_count' => $top,
                'expected_count' => round($industryExpectedCounts[$optKey], 1),
                'target' => $industryTarget,
                'is_gap' => $top < $industryTarget,
                'deficit' => max(0, $industryTarget - $top),
            ];
        }

        // Source coverage.
        $sources = Source::query()
            ->withCount([
                'designs as total_count',
                'designs as published_count' => static fn (Builder $q) => $q->where('status', DesignStatus::Published->value),
            ])
            ->orderBy('name')
            ->get();

        $sourceRows = $sources->map(static function (Source $source) use ($sourceTarget): array {
            $publishedCount = (int) ($source->published_count ?? 0);
            $totalCount = (int) ($source->total_count ?? 0);

            return [
                'id' => $source->id,
                'name' => $source->name,
                'kind' => $source->kind->value,
                'active' => $source->active,
                'published_count' => $publishedCount,
                'total_count' => $totalCount,
                'target' => $sourceTarget,
                'is_gap' => $publishedCount < $sourceTarget,
                'deficit' => max(0, $sourceTarget - $publishedCount),
                'last_crawled_at' => $source->last_crawled_at?->toIso8601String(),
            ];
        })->values()->all();

        return [
            'taxonomy_version' => $targetVersion,
            'status_counts' => $statusCounts,
            'total_designs' => $totalDesigns,
            'published_total' => $publishedTotal,
            'targets' => [
                'visual_style' => $visualStyleTarget,
                'core_option' => $coreOptionTarget,
                'industry' => $industryTarget,
                'source' => $sourceTarget,
            ],
            'core_attributes' => $coreSections,
            'industries' => $industryRows,
            'sources' => $sourceRows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return ?\Closure(QueryBuilder, 'ov'|'base_attr'): void
     */
    private function buildChoiceCondition(array $filter): ?\Closure
    {
        $values = [];

        if (isset($filter['values']) && is_array($filter['values'])) {
            foreach ($filter['values'] as $v) {
                if (is_string($v) && $v !== '') {
                    $values[] = $v;
                }
            }
        } elseif (isset($filter['value']) && is_string($filter['value']) && $filter['value'] !== '') {
            $values[] = $filter['value'];
        }

        if ($values === []) {
            return null;
        }

        return static function (QueryBuilder $sub, string $alias) use ($values): void {
            $sub->whereIn("{$alias}.value", $values);
        };
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return ?\Closure(QueryBuilder, 'ov'|'base_attr'): void
     */
    private function buildRangeCondition(array $filter): ?\Closure
    {
        $min = isset($filter['min']) && $filter['min'] !== '' && is_numeric($filter['min']) ? (float) $filter['min'] : null;
        $max = isset($filter['max']) && $filter['max'] !== '' && is_numeric($filter['max']) ? (float) $filter['max'] : null;

        if ($min === null && $max === null) {
            return null;
        }

        $isMysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        return static function (QueryBuilder $sub, string $alias) use ($min, $max, $isMysql): void {
            $sub->whereNotNull("{$alias}.value");
            if ($min !== null) {
                if ($alias === 'ov') {
                    $sub->whereRaw($isMysql ? 'CAST(ov.value AS DECIMAL(14,4)) >= ?' : 'CAST(ov.value AS REAL) >= ?', [$min]);
                } else {
                    $sub->whereRaw($isMysql ? 'CAST(base_attr.value AS DECIMAL(14,4)) >= ?' : 'CAST(base_attr.value AS REAL) >= ?', [$min]);
                }
            }
            if ($max !== null) {
                if ($alias === 'ov') {
                    $sub->whereRaw($isMysql ? 'CAST(ov.value AS DECIMAL(14,4)) <= ?' : 'CAST(ov.value AS REAL) <= ?', [$max]);
                } else {
                    $sub->whereRaw($isMysql ? 'CAST(base_attr.value AS DECIMAL(14,4)) <= ?' : 'CAST(base_attr.value AS REAL) <= ?', [$max]);
                }
            }
        };
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return ?\Closure(QueryBuilder, 'ov'|'base_attr'): void
     */
    private function buildTagThresholdCondition(array $filter): ?\Closure
    {
        $rawThreshold = $filter['min_probability'] ?? $filter['threshold'] ?? null;
        if ($rawThreshold === null || $rawThreshold === '' || ! is_numeric($rawThreshold)) {
            return null;
        }

        $threshold = max(0.0, min(1.0, (float) $rawThreshold));
        $isMysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        return static function (QueryBuilder $sub, string $alias) use ($threshold, $isMysql): void {
            $sub->whereNotNull("{$alias}.value");
            if ($alias === 'ov') {
                $sub->whereRaw($isMysql ? 'CAST(ov.value AS DECIMAL(14,4)) >= ?' : 'CAST(ov.value AS REAL) >= ?', [$threshold]);
            } else {
                $sub->whereRaw($isMysql ? 'CAST(base_attr.value AS DECIMAL(14,4)) >= ?' : 'CAST(base_attr.value AS REAL) >= ?', [$threshold]);
            }
        };
    }
}
