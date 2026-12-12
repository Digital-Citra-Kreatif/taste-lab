<?php

declare(strict_types=1);

namespace TasteLab\Curation\Console;

use Illuminate\Console\Command;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Curation\Services\CurationPipeline;

final class ReembedCommand extends Command
{
    protected $signature = 'taste:reembed
        {--model= : Override embedding model (defaults to config taste.embeddings.model)}
        {--kind=all : Embedding kind to regenerate (all, image, text)}
        {--design= : Optional single design ID}
        {--no-force : Skip designs that already have an embedding for the current capture and model}
        {--queue : Dispatch jobs to the queue instead of running synchronously with progress}';

    protected $description = 'Re-embed all captured designs in the library with progress reporting (SPEC §6.6).';

    public function handle(CurationPipeline $pipeline): int
    {
        if (AiProfile::isEmberOnly()) {
            $this->warn('Ember-only mode (TASTE_AI_PROFILE=ember): embeddings are deferred because Meta has no embedding model.');
            $this->warn('Unset TASTE_AI_PROFILE (or set it to multi) with OpenRouter funded, then re-run taste:reembed to backfill.');

            return self::SUCCESS;
        }

        $kind = (string) $this->option('kind');
        if (! in_array($kind, ['all', 'image', 'text'], true)) {
            $this->error("Invalid kind [{$kind}]. Expected all, image, or text.");

            return self::INVALID;
        }

        $modelOpt = $this->option('model');
        $model = is_string($modelOpt) && trim($modelOpt) !== '' ? trim($modelOpt) : null;
        $designOpt = $this->option('design');
        $designId = is_string($designOpt) && trim($designOpt) !== '' ? trim($designOpt) : null;
        $force = ! (bool) $this->option('no-force');
        $sync = ! (bool) $this->option('queue');

        $bar = null;

        $count = $pipeline->reembed(
            model: $model,
            which: $kind,
            designId: $designId,
            force: $force,
            sync: $sync,
            onProgress: function ($design, int $current, int $total) use (&$bar): void {
                if ($bar === null) {
                    $bar = $this->output->createProgressBar($total);
                    $bar->start();
                }
                $bar->advance();
            },
        );

        if ($bar !== null) {
            $bar->finish();
            $this->newLine();
        }

        $activeModel = $model ?? (string) config('taste.embeddings.model');
        $this->info("Re-embed ({$kind}) finished for {$count} design(s) using model [{$activeModel}].");

        return self::SUCCESS;
    }
}
