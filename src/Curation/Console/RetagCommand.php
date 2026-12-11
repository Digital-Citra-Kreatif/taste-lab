<?php

declare(strict_types=1);

namespace TasteLab\Curation\Console;

use Illuminate\Console\Command;
use TasteLab\Curation\Services\CurationPipeline;
use TasteLab\Curation\Services\TaggingService;

final class RetagCommand extends Command
{
    protected $signature = 'taste:retag
        {--to-version= : Target taxonomy version (defaults to latest)}
        {--from-version= : Previous taxonomy version to diff against}
        {--attribute=* : Specific attribute keys to re-tag (auto-diffs if omitted)}
        {--design= : Optional single design ID}
        {--force : Re-tag even if target-version rows already exist}
        {--sync : Run synchronously instead of queuing}';

    protected $description = 'Re-tag affected attributes across designs after a taxonomy version change.';

    public function handle(CurationPipeline $pipeline, TaggingService $tagging): int
    {
        $toOpt = $this->option('to-version');
        $fromOpt = $this->option('from-version');
        $toVersion = is_numeric($toOpt) ? (int) $toOpt : TaggingService::currentTaxonomyVersion();
        $fromVersion = is_numeric($fromOpt) ? (int) $fromOpt : max(1, $toVersion - 1);

        /** @var list<string> $explicit */
        $explicit = array_values(array_filter(array_map('strval', (array) $this->option('attribute'))));
        $affected = $explicit !== [] ? $explicit : $tagging->affectedAttributes($fromVersion, $toVersion);

        $designOpt = $this->option('design');
        $designId = is_string($designOpt) && trim($designOpt) !== '' ? trim($designOpt) : null;

        $this->info(sprintf(
            'Re-tagging v%d -> v%d (affected attributes: %s)',
            $fromVersion,
            $toVersion,
            $affected !== [] ? implode(', ', $affected) : 'none (carrying forward unchanged)',
        ));

        $dispatched = $pipeline->retag(
            fromVersion: $fromVersion,
            toVersion: $toVersion,
            onlyAttributeKeys: $affected,
            designId: $designId,
            force: (bool) $this->option('force'),
            sync: (bool) $this->option('sync'),
        );

        $this->info("Scheduled re-tag across {$dispatched} captured design(s).");

        return self::SUCCESS;
    }
}
