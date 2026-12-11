<?php

declare(strict_types=1);

namespace TasteLab\Ai\Console;

use Illuminate\Console\Command;
use TasteLab\Ai\Models\AiCall;

/**
 * Prunes stored prompt and response bodies older than config('taste.ai.prompt_retention_days')
 * while keeping usage, token, and cost telemetry intact (SPEC §11.4).
 */
final class PruneAiPromptsCommand extends Command
{
    protected $signature = 'taste:ai:prune-prompts {--days= : Retention period in days (default: taste.ai.prompt_retention_days)}';

    protected $description = 'Clear stored prompt and response bodies in taste_ai_calls older than the retention period';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        $days = $daysOption !== null && $daysOption !== ''
            ? (int) $daysOption
            : (int) config('taste.ai.prompt_retention_days', 14);

        $days = max(1, $days);
        $cutoff = now()->subDays($days);

        $pruned = AiCall::query()
            ->where('created_at', '<', $cutoff)
            ->where(function ($query): void {
                $query->whereNotNull('prompt_body')
                    ->orWhereNotNull('response_body');
            })
            ->update([
                'prompt_body' => null,
                'response_body' => null,
            ]);

        $this->info("Pruned stored prompt/response bodies from {$pruned} AI call log row(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
