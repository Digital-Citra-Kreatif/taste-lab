<?php

declare(strict_types=1);

namespace App\Services\Taste\Profile;

/**
 * Result of applying SPEC §9.1 grounding rules to a raw Profile Writer response.
 */
final readonly class GroundingEvaluationResult
{
    /**
     * @param  array<string, mixed>  $cleanedOutput
     * @param  list<string>  $failures
     */
    public function __construct(
        public array $cleanedOutput,
        public int $checkedPolarCount,
        public int $droppedPolarCount,
        public int $checkedAllCount,
        public int $droppedAllCount,
        public float $dropRatio,
        public array $failures,
    ) {}

    public function exceedsThreshold(float $maxDropRatio = 0.20): bool
    {
        return $this->dropRatio > $maxDropRatio;
    }
}
