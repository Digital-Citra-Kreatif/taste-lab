<?php

declare(strict_types=1);

namespace TasteLab\Ai\Tiers;

use Illuminate\Support\Collection;
use Laravel\Ai\Responses\Data\GeneratedImage;

/**
 * Normalized result from a tier execution (text, structured JSON, or generated images).
 */
final readonly class TierResponse
{
    /**
     * @param  array<string, mixed>|null  $structured
     * @param  Collection<int, GeneratedImage>|null  $images
     */
    public function __construct(
        public string $tier,
        public string $provider,
        public string $model,
        public int $attempt,
        public string $text,
        public ?array $structured = null,
        public ?Collection $images = null,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public ?int $cachedTokens = null,
        public ?float $costUsd = null,
        public int $latencyMs = 0,
    ) {}
}
