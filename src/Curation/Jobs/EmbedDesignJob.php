<?php

declare(strict_types=1);

namespace TasteLab\Curation\Jobs;

use App\Models\Taste\Design;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Jobs\Middleware\EnforceAiBudget;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Services\EmbeddingService;

final class EmbedDesignJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 4;

    /**
     * @param  'all'|'image'|'text'  $which
     */
    public function __construct(
        public readonly string $designId,
        public readonly string $which = 'all',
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

    public function handle(EmbeddingService $embeddings): void
    {
        // Ember-only mode: embeddings are deferred (skipped, not failed) so
        // the job succeeds immediately without retries or OpenRouter calls.
        // `taste:reembed` backfills once the profile returns to `multi`.
        if (AiProfile::isEmberOnly()) {
            return;
        }

        $design = Design::query()->find($this->designId);
        if (! $design instanceof Design) {
            return;
        }

        $embeddings->embed($design, which: $this->which, force: $this->force);
    }
}
