<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\Source;
use App\Models\Taste\TaxonomyAttribute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use InvalidArgumentException;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Curation\Jobs\CaptureDesignJob;
use TasteLab\Curation\Jobs\DescribeDesignJob;
use TasteLab\Curation\Jobs\EmbedDesignJob;
use TasteLab\Curation\Jobs\MeasureDesignJob;
use TasteLab\Curation\Jobs\QualityGateAndDedupeJob;
use TasteLab\Curation\Jobs\RetagTaxonomyJob;
use TasteLab\Curation\Jobs\TagDesignJob;

/**
 * Unified orchestration entry point for the Taste Lab curator pipeline.
 * Designed so W7's CurationActions contract can bind directly to this service.
 */
final class CurationPipeline
{
    public const array VALID_STEPS = [
        'capture',
        'measure',
        'describe',
        'tag',
        'embed',
        'quality',
        'quality_gate',
        'ai',
        'all',
    ];

    public function __construct(
        private readonly DiscoveryService $discovery,
        private readonly TaggingService $tagging,
        private readonly EmbeddingService $embeddings,
    ) {}

    public function discoverSource(
        Source $source,
        ?int $limit = null,
        bool $dispatchPipeline = true,
        bool $captureOnly = false,
        bool $sync = false,
    ): CrawlRun {
        $result = $this->discovery->discover($source, $limit);

        if ($dispatchPipeline) {
            foreach ($result['designs'] as $design) {
                if ($captureOnly) {
                    $this->dispatchCaptureAndMeasure($design, sync: $sync);
                } else {
                    $this->dispatchPipeline($design, sync: $sync);
                }
            }
        }

        return $result['crawl_run'];
    }

    /**
     * @return Collection<int, CrawlRun>
     */
    public function discoverAll(
        ?int $limit = null,
        bool $dispatchPipeline = true,
        bool $captureOnly = false,
        bool $sync = false,
    ): Collection {
        $runs = new Collection;
        $sources = Source::query()->active()->orderBy('kind')->orderBy('name')->get();

        foreach ($sources as $source) {
            $runs->push($this->discoverSource($source, $limit, $dispatchPipeline, $captureOnly, $sync));
        }

        return $runs;
    }

    public function captureUrl(
        string $url,
        ?Source $source = null,
        ?string $siteName = null,
        bool $force = false,
        bool $runFullPipeline = true,
        bool $captureOnly = false,
        bool $sync = true,
    ): Design {
        $normalized = DiscoveryService::normalizeCandidateUrl($url) ?? Design::normalizeUrl($url);

        $existing = Design::withTrashed()->where('url', $normalized)->first();
        if ($existing instanceof Design) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            $design = $existing;
        } else {
            $source ??= Source::query()->firstOrCreate(
                ['name' => 'Manual CLI Captures', 'kind' => SourceKind::Manual->value],
                ['config' => [], 'active' => true],
            );

            $design = Design::query()->create([
                'url' => $normalized,
                'site_name' => $siteName,
                'source_id' => $source->id,
                'source_kind' => $source->kind,
                'status' => DesignStatus::Pending,
            ]);
        }

        if ($captureOnly) {
            $this->dispatchCaptureAndMeasure($design, forceCapture: $force, sync: $sync);
        } elseif ($runFullPipeline) {
            $this->dispatchPipeline($design, forceCapture: $force, sync: $sync);
        } else {
            $this->rerunStep('capture', $design, force: $force, sync: $sync);
        }

        return $design->fresh() ?? $design;
    }

    public function dispatchPipeline(Design $design, bool $forceCapture = false, bool $sync = false): void
    {
        if ($this->shouldSkipCaptureDispatch($design, $forceCapture)) {
            return;
        }

        $jobs = [
            new CaptureDesignJob($design->id, $forceCapture),
            new MeasureDesignJob($design->id),
            new DescribeDesignJob($design->id, $forceCapture),
            new TagDesignJob($design->id),
        ];

        // Ember-only mode: the embed stage is deferred (Meta has no embedding
        // model), not failed — designs still reach the quality gate/library.
        if (! AiProfile::isEmberOnly()) {
            $jobs[] = new EmbedDesignJob($design->id, 'all', $forceCapture);
        }

        $jobs[] = new QualityGateAndDedupeJob($design->id);

        $this->runOrChain($jobs, $sync);
    }

    public function dispatchCaptureAndMeasure(Design $design, bool $forceCapture = false, bool $sync = false): void
    {
        if ($this->shouldSkipCaptureDispatch($design, $forceCapture)) {
            return;
        }

        $jobs = [
            new CaptureDesignJob($design->id, $forceCapture),
            new MeasureDesignJob($design->id),
        ];

        $this->runOrChain($jobs, $sync);
    }

    public function dispatchAiStages(Design $design, bool $force = false, bool $sync = false): void
    {
        $jobs = [
            new DescribeDesignJob($design->id, $force),
            new TagDesignJob($design->id),
        ];

        if (! AiProfile::isEmberOnly()) {
            $jobs[] = new EmbedDesignJob($design->id, 'all', $force);
        }

        $jobs[] = new QualityGateAndDedupeJob($design->id);

        $this->runOrChain($jobs, $sync);
    }

    public function rerunStep(string $step, Design $design, bool $force = false, bool $sync = false): void
    {
        $normalized = strtolower(trim($step));

        match ($normalized) {
            'capture' => $this->runOrDispatch(new CaptureDesignJob($design->id, $force), $sync),
            'measure' => $this->runOrDispatch(new MeasureDesignJob($design->id), $sync),
            'describe' => $this->runOrDispatch(new DescribeDesignJob($design->id, $force), $sync),
            'tag' => $this->runOrDispatch(new TagDesignJob($design->id), $sync),
            // Deferred in ember-only mode: dispatching nothing keeps reruns
            // honest (no fake "embedded" success, no failure churn).
            'embed' => AiProfile::isEmberOnly()
                ? null
                : $this->runOrDispatch(new EmbedDesignJob($design->id, 'all', $force), $sync),
            'quality', 'quality_gate' => $this->runOrDispatch(new QualityGateAndDedupeJob($design->id), $sync),
            'ai' => $this->dispatchAiStages($design, $force, $sync),
            'all' => $this->dispatchPipeline($design, $force, $sync),
            default => throw new InvalidArgumentException("Unsupported pipeline step [{$step}]. Expected one of: ".implode(', ', self::VALID_STEPS)),
        };
    }

    /**
     * Trigger a Search-source crawl targeting a coverage gap (SPEC §6.8).
     */
    public function fillGap(
        string $attributeKey,
        string $optionKey,
        ?int $limit = 20,
        bool $dispatchPipeline = true,
        bool $captureOnly = false,
        bool $sync = false,
        ?string $label = null,
    ): CrawlRun {
        $source = $this->upsertGapSource($attributeKey, $optionKey, $limit, $label);

        return $this->discoverSource($source, $limit, $dispatchPipeline, $captureOnly, $sync);
    }

    public function upsertGapSource(
        string $attributeKey,
        string $optionKey,
        ?int $limit = 20,
        ?string $label = null,
    ): Source {
        $attr = TaxonomyAttribute::query()
            ->forVersion(TaggingService::currentTaxonomyVersion())
            ->where('key', $attributeKey)
            ->first();

        $optionLabel = $label ?? ($attr?->options[$optionKey] ?? str_replace(['_', '-'], ' ', $optionKey));

        $query = $attributeKey === 'industry'
            ? "award winning {$optionLabel} website"
            : "award winning {$optionLabel} web design website";

        return Source::query()->updateOrCreate(
            ['name' => "Gap Fill: {$attributeKey}={$optionKey}", 'kind' => SourceKind::Search->value],
            [
                'config' => [
                    'query' => $query,
                    'attribute_key' => $attributeKey,
                    'option_key' => $optionKey,
                    'limit' => $limit ?? 20,
                ],
                'active' => true,
            ],
        );
    }

    /**
     * Re-tag designs after a taxonomy version change (only affected attributes).
     *
     * @param  list<string>|null  $onlyAttributeKeys
     */
    public function retag(
        ?int $fromVersion = null,
        ?int $toVersion = null,
        ?array $onlyAttributeKeys = null,
        ?string $designId = null,
        bool $force = false,
        bool $sync = false,
    ): int {
        $targetVersion = $toVersion ?? TaggingService::currentTaxonomyVersion();
        $sourceVersion = $fromVersion ?? max(1, $targetVersion - 1);

        $affectedKeys = $onlyAttributeKeys !== null && $onlyAttributeKeys !== []
            ? $onlyAttributeKeys
            : $this->tagging->affectedAttributes($sourceVersion, $targetVersion);

        $query = Design::query()
            ->whereNotNull('current_capture_id')
            ->whereNotIn('status', [DesignStatus::Duplicate->value, DesignStatus::Rejected->value]);

        if ($designId !== null) {
            $query->where('id', $designId);
        }

        $count = $query->count();

        $job = new RetagTaxonomyJob(
            fromVersion: $sourceVersion,
            toVersion: $targetVersion,
            explicitAttributeKeys: $affectedKeys,
            designId: $designId,
            force: $force,
            sync: $sync,
        );

        if ($sync) {
            dispatch_sync($job);
        } else {
            dispatch($job);
        }

        return $count;
    }

    /**
     * Re-embed the design library (e.g. after changing config('taste.embeddings.model')).
     *
     * @param  'all'|'image'|'text'  $which
     * @param  (callable(Design, int, int): void)|null  $onProgress
     */
    public function reembed(
        ?string $model = null,
        string $which = 'all',
        ?string $designId = null,
        bool $force = true,
        bool $sync = true,
        ?callable $onProgress = null,
    ): int {
        // Ember-only mode defers embeddings entirely; nothing is backfilled
        // until the profile returns to `multi` (OpenRouter funded).
        if (AiProfile::isEmberOnly()) {
            return 0;
        }

        if ($model !== null && $model !== '') {
            config(['taste.embeddings.model' => $model]);
        }

        $query = Design::query()
            ->whereNotNull('current_capture_id')
            ->whereNotIn('status', [DesignStatus::Duplicate->value, DesignStatus::Rejected->value]);

        if ($designId !== null) {
            $query->where('id', $designId);
        }

        $designs = $query->get();
        $total = $designs->count();

        foreach ($designs as $index => $design) {
            if ($sync) {
                $this->embeddings->embed($design, which: $which, force: $force);
            } else {
                EmbedDesignJob::dispatch($design->id, $which, $force);
            }

            if ($onProgress !== null) {
                $onProgress($design, $index + 1, $total);
            }
        }

        return $total;
    }

    /**
     * Do not dispatch new captures for designs that permanently failed
     * capture, or once the published cap is reached. Designs that already
     * have a capture (or forced re-captures) are never skipped here; the
     * capture job itself re-checks both conditions at run time.
     */
    private function shouldSkipCaptureDispatch(Design $design, bool $forceCapture): bool
    {
        if ($forceCapture || $design->current_capture_id !== null) {
            return false;
        }

        if ($design->capture_failed_at !== null) {
            return true;
        }

        $cap = (int) config('taste.curation.published_cap', 300);

        return $cap > 0
            && Design::query()->where('status', DesignStatus::Published->value)->count() >= $cap;
    }

    /**
     * @param  list<object>  $jobs
     */
    private function runOrChain(array $jobs, bool $sync): void
    {
        if ($sync) {
            foreach ($jobs as $job) {
                dispatch_sync($job);
            }

            return;
        }

        Bus::chain($jobs)->dispatch();
    }

    private function runOrDispatch(object $job, bool $sync): void
    {
        if ($sync) {
            dispatch_sync($job);

            return;
        }

        dispatch($job);
    }
}
