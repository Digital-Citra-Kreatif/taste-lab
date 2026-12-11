<?php

declare(strict_types=1);

namespace TasteLab\Curation\Jobs;

use App\Models\Taste\Source;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Services\CurationPipeline;
use TasteLab\Curation\Services\DiscoveryService;

final class DiscoverSourceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly string $sourceId,
        public readonly ?int $limit = null,
        public readonly bool $dispatchPipeline = true,
        public readonly bool $captureOnly = false,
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

    public function handle(DiscoveryService $discovery, CurationPipeline $pipeline): void
    {
        $source = Source::query()->find($this->sourceId);
        if (! $source instanceof Source) {
            return;
        }

        $result = $discovery->discover($source, $this->limit);

        if (! $this->dispatchPipeline) {
            return;
        }

        foreach ($result['designs'] as $design) {
            if ($this->captureOnly) {
                $pipeline->dispatchCaptureAndMeasure($design);
            } else {
                $pipeline->dispatchPipeline($design);
            }
        }
    }
}
