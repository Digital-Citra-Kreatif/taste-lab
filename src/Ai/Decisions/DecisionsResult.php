<?php

declare(strict_types=1);

namespace TasteLab\Ai\Decisions;

use TasteLab\Decisions\Responses\DecisionResponse;

/**
 * Wraps a DecisionResponse with calibration status when produced by the cheap-tier fallback.
 */
final readonly class DecisionsResult
{
    public function __construct(
        public DecisionResponse $response,
        public bool $uncalibrated = false,
        public ?string $fallbackModel = null,
    ) {}
}
