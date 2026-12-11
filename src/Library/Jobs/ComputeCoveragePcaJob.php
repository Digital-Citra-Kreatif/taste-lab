<?php

declare(strict_types=1);

namespace TasteLab\Library\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use TasteLab\Library\Services\CoveragePcaService;

/**
 * Computes and caches the 2-D PCA projection of published library image
 * embeddings for the Coverage dashboard (SPEC §6.8).
 */
final class ComputeCoveragePcaJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly ?string $model = null,
        public readonly ?int $taxonomyVersion = null,
    ) {}

    public function handle(CoveragePcaService $pcaService): void
    {
        $pcaService->computeAndCache($this->model, $this->taxonomyVersion);
    }
}
