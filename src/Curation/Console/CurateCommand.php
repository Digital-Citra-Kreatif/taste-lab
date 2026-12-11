<?php

declare(strict_types=1);

namespace TasteLab\Curation\Console;

use App\Enums\Taste\SourceKind;
use App\Models\Taste\Source;
use Illuminate\Console\Command;
use TasteLab\Curation\Services\CurationPipeline;

final class CurateCommand extends Command
{
    protected $signature = 'taste:curate
        {source? : Source ID, name, or kind (gallery/own/manual/search)}
        {--limit= : Maximum designs to discover per source}
        {--capture-only : Run discover + capture + measure only (skip paid AI describe/tag/embed/quality steps)}
        {--no-dispatch : Discover URLs only without running capture/pipeline jobs}
        {--sync : Run pipeline jobs synchronously in this process}';

    protected $description = 'Discover designs from configured sources and queue or run the curation pipeline.';

    public function handle(CurationPipeline $pipeline): int
    {
        $sourceArg = $this->argument('source');
        $limitOpt = $this->option('limit');
        $limit = is_numeric($limitOpt) ? max(1, (int) $limitOpt) : null;
        $captureOnly = (bool) $this->option('capture-only');
        $dispatchPipeline = ! (bool) $this->option('no-dispatch');
        $sync = (bool) $this->option('sync');

        $sources = $this->resolveSources(is_string($sourceArg) ? $sourceArg : null);
        if ($sources->isEmpty()) {
            $this->warn('No matching active sources found.');

            return self::FAILURE;
        }

        foreach ($sources as $source) {
            $this->info("Discovering source [{$source->name}] ({$source->kind->value})...");
            $run = $pipeline->discoverSource(
                source: $source,
                limit: $limit,
                dispatchPipeline: $dispatchPipeline,
                captureOnly: $captureOnly,
                sync: $sync,
            );

            $stats = $run->stats ?? [];
            $this->line(sprintf(
                '  Run %s (%s): discovered=%d, skipped_existing=%d, candidates=%d',
                $run->id,
                $run->status->value,
                (int) ($stats['discovered'] ?? 0),
                (int) ($stats['skipped_existing'] ?? 0),
                (int) ($stats['candidates_seen'] ?? 0),
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Source>
     */
    private function resolveSources(?string $sourceArg): \Illuminate\Database\Eloquent\Collection
    {
        if ($sourceArg === null || trim($sourceArg) === '') {
            return Source::query()->active()->orderBy('kind')->orderBy('name')->get();
        }

        $arg = trim($sourceArg);

        $byKind = SourceKind::tryFrom(strtolower($arg));
        if ($byKind !== null) {
            return Source::query()->active()->where('kind', $byKind->value)->orderBy('name')->get();
        }

        return Source::query()
            ->where('id', $arg)
            ->orWhere('name', $arg)
            ->get();
    }
}
