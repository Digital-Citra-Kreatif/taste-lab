<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class SwipeConfidenceData implements Arrayable, JsonSerializable
{
    public function __construct(
        public float $confidence,
        public int $percent,
        public ?int $estimatedRemaining,
        public int $settledGroups,
        public int $totalCoreGroups,
        public ?float $rollingAccuracy,
        public bool $converged,
        public bool $reachedCap,
        public bool $mixedTaste,
        public ?string $stopReason = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'confidence' => $this->confidence,
            'percent' => $this->percent,
            'estimated_remaining' => $this->estimatedRemaining,
            'settled_groups' => $this->settledGroups,
            'total_core_groups' => $this->totalCoreGroups,
            'rolling_accuracy' => $this->rollingAccuracy,
            'converged' => $this->converged,
            'reached_cap' => $this->reachedCap,
            'mixed_taste' => $this->mixedTaste,
            'stop_reason' => $this->stopReason,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
