<?php

declare(strict_types=1);

namespace TasteLab\Curation\Console;

use App\Models\Taste\Source;
use Illuminate\Console\Command;
use TasteLab\Curation\Services\CurationPipeline;
use Throwable;

final class CaptureCommand extends Command
{
    protected $signature = 'taste:capture
        {url* : One or more website URLs to capture}
        {--source= : Optional source ID or name}
        {--force : Re-capture even if a fresh capture already exists}
        {--capture-only : Run capture + measure only (skip AI describe/tag/embed/quality steps)}
        {--no-pipeline : Capture screenshot/HTML only without measure or AI steps}
        {--sync : Execute jobs synchronously (default when running from CLI)}
        {--queue : Dispatch jobs to the queue instead of running synchronously}';

    protected $description = 'Capture one or more URLs and run the curation pipeline.';

    public function handle(CurationPipeline $pipeline): int
    {
        /** @var list<string> $urls */
        $urls = (array) $this->argument('url');
        $sourceOpt = $this->option('source');
        $source = null;

        if (is_string($sourceOpt) && trim($sourceOpt) !== '') {
            $source = Source::query()
                ->where('id', trim($sourceOpt))
                ->orWhere('name', trim($sourceOpt))
                ->first();
        }

        $force = (bool) $this->option('force');
        $captureOnly = (bool) $this->option('capture-only');
        $runFullPipeline = ! (bool) $this->option('no-pipeline');
        $sync = ! (bool) $this->option('queue');

        $failures = 0;

        foreach ($urls as $url) {
            $this->info("Capturing {$url}...");
            try {
                $design = $pipeline->captureUrl(
                    url: $url,
                    source: $source,
                    force: $force,
                    runFullPipeline: $runFullPipeline,
                    captureOnly: $captureOnly,
                    sync: $sync,
                );

                $this->line("  OK design={$design->id} status={$design->status->value} capture={$design->current_capture_id}");
            } catch (Throwable $e) {
                $failures++;
                $this->error("  FAIL {$url}: {$e->getMessage()}");
            }
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
