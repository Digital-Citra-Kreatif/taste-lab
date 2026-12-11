<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class SwipeRoundData implements Arrayable, JsonSerializable
{
    public function __construct(
        public int $round,
        public int $position,
        public int $roundSize,
        public int $remainingInRound,
        public bool $roundComplete,
        public int $totalSwipes,
        public int $minSwipes,
        public int $maxSwipes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'round' => $this->round,
            'position' => $this->position,
            'round_size' => $this->roundSize,
            'remaining_in_round' => $this->remainingInRound,
            'round_complete' => $this->roundComplete,
            'total_swipes' => $this->totalSwipes,
            'min_swipes' => $this->minSwipes,
            'max_swipes' => $this->maxSwipes,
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
