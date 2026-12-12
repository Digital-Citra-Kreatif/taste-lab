<?php

declare(strict_types=1);

namespace TasteLab\Curation\Jobs;

use App\Models\Taste\Design;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Services\DescriptionService;

final class DescribeDesignJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 4;

    /** Reasoning-model calls (Meta Ember) can exceed the 60s worker default. */
    public int $timeout = 900;

    public function __construct(
        public readonly string $designId,
        public readonly bool $force = false,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 60, 180];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new EnforceAiBudget(AiCall::SCOPE_CURATION)];
    }

    public function handle(DescriptionService $descriptions): void
    {
        $design = Design::query()->find($this->designId);
        if (! $design instanceof Design) {
            return;
        }

        $descriptions->describe($design, force: $this->force);
    }
}
