<?php

declare(strict_types=1);

namespace TasteLab\Curation\Console;

use App\Models\Taste\Design;
use Illuminate\Console\Command;
use TasteLab\Curation\Services\CurationPipeline;
use Throwable;

final class RerunPipelineCommand extends Command
{
    protected $signature = 'taste:pipeline:rerun
        {step : Pipeline step (capture, measure, describe, tag, embed, quality, ai, all)}
        {design? : Optional design ID or normalized URL (omit to target matching designs)}
        {--status= : Filter designs by status when design is omitted}
        {--limit= : Limit number of designs when design is omitted}
        {--force : Force re-execution even when cached/existing results exist}
        {--sync : Run synchronously instead of dispatching to the queue}';

    protected $description = 'Re-run an individual curation pipeline step (or remaining AI steps) on one or many designs.';

    public function handle(CurationPipeline $pipeline): int
    {
        $step = (string) $this->argument('step');
        if (! in_array(strtolower($step), CurationPipeline::VALID_STEPS, true)) {
            $this->error("Invalid step [{$step}]. Must be one of: ".implode(', ', CurationPipeline::VALID_STEPS));

            return self::INVALID;
        }

        $designArg = $this->argument('design');
        $force = (bool) $this->option('force');
        $sync = (bool) $this->option('sync');

        $query = Design::query();

        if (is_string($designArg) && trim($designArg) !== '') {
            $needle = trim($designArg);
            $normalized = Design::normalizeUrl($needle);
            $query->where(static function ($q) use ($needle, $normalized): void {
                $q->where('id', $needle)->orWhere('url', $normalized);
            });
        } else {
            // --force means "re-run regardless": it must not be silently
            // limited by a --status filter (e.g. forcing real AI output over
            // published demo-seeded designs). Without --force the filter applies.
            $status = $this->option('status');
            if (! $force && is_string($status) && trim($status) !== '') {
                $query->where('status', trim($status));
            }
            if (strtolower($step) !== 'capture' && strtolower($step) !== 'all') {
                $query->whereNotNull('current_capture_id');
            }
            $limit = $this->option('limit');
            if (is_numeric($limit) && (int) $limit > 0) {
                $query->limit((int) $limit);
            }
        }

        $designs = $query->orderBy('created_at')->get();
        if ($designs->isEmpty()) {
            $this->warn('No matching designs found.');

            return self::FAILURE;
        }

        $failures = 0;
        $bar = $this->output->createProgressBar($designs->count());
        $bar->start();

        foreach ($designs as $design) {
            try {
                $pipeline->rerunStep($step, $design, force: $force, sync: $sync);
            } catch (Throwable $e) {
                $failures++;
                $this->newLine();
                $this->error("Design {$design->id} ({$design->url}): {$e->getMessage()}");
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info(sprintf('Processed %d design(s) for step [%s] (failures: %d).', $designs->count(), $step, $failures));

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
