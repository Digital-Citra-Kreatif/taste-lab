<?php

declare(strict_types=1);

namespace TasteLab\Curation\Jobs;

use App\Models\Taste\Design;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use TasteLab\Ai\Exceptions\BudgetExceededException;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Services\MeasurementService;

final class MeasureDesignJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly string $designId,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 60];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new EnforceAiBudget(AiCall::SCOPE_CURATION)];
    }

    public function handle(MeasurementService $measurement): void
    {
        $design = Design::query()->find($this->designId);
        if (! $design instanceof Design) {
            return;
        }

        try {
            $measurement->measure($design);
        } catch (BudgetExceededException) {
            $this->release(3600);
        }
    }
}
