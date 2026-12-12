<?php

declare(strict_types=1);

namespace App\Jobs\Taste;

use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\Generation;
use App\Services\Taste\Create\CreateFeedbackService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tags a direction screenshot and folds the user's like/dislike into the
 * originating session's posterior as a generation-kind observation (SPEC §10.4).
 */
final class RecordGenerationFeedbackJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public string $generationId,
        public string $verdict,
    ) {}

    public function handle(CreateFeedbackService $service): void
    {
        $generation = Generation::query()->findOrFail($this->generationId);
        $verdict = SwipeVerdict::from($this->verdict);

        $service->record($generation, $verdict);
    }
}
