<?php

declare(strict_types=1);

namespace App\Console\Commands\Taste;

use App\Enums\Taste\GenerationKind;
use App\Enums\Taste\GenerationStatus;
use App\Models\Taste\Generation;
use Illuminate\Console\Command;

/**
 * Marks Create brief runs whose worker died mid-flight as terminal
 * (failed: interrupted). A processing row older than the configured
 * threshold (default longer than the job timeout) cannot still be
 * owned by a live worker; a pending row that old was never picked up.
 * Sweeping releases the idempotency key so a fresh run can start, and
 * the job refuses to execute a terminal row if it is ever redispatched.
 */
final class SweepInterruptedCreateRunsCommand extends Command
{
    protected $signature = 'taste:create:sweep-interrupted {--seconds= : Override the stale threshold in seconds}';

    protected $description = 'Fail Create runs left pending/processing by a dead worker as interrupted';

    public function handle(): int
    {
        $seconds = $this->option('seconds');
        $threshold = $seconds !== null && is_numeric($seconds)
            ? (int) $seconds
            : (int) config('taste.create.interrupted_after_seconds', 2100);
        $cutoff = now()->subSeconds(max(1, $threshold));

        $stale = Generation::query()
            ->where('kind', GenerationKind::Brief->value)
            ->whereIn('status', [GenerationStatus::Pending->value, GenerationStatus::Processing->value])
            ->where('updated_at', '<', $cutoff)
            ->get();

        foreach ($stale as $run) {
            $output = is_array($run->output) ? $run->output : [];
            $output['progress'] = [
                'step' => 'failed',
                'steps' => ['queued', 'references', 'brief', 'directions', 'clone_check', 'done'],
                'failed' => true,
                'updated_at' => now()->toIso8601String(),
            ];

            $run->forceFill([
                'status' => GenerationStatus::Failed,
                'error' => sprintf('failed: interrupted — no worker heartbeat for over %d seconds; swept at %s', $threshold, now()->toIso8601String()),
                'output' => $output,
                'idempotency_key' => $run->idempotency_key !== null && $run->idempotency_key !== ''
                    ? 'released:'.$run->id
                    : $run->idempotency_key,
            ])->save();
        }

        $this->info(sprintf('Swept %d interrupted Create run(s).', $stale->count()));

        return self::SUCCESS;
    }
}
