<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class SwipeSummaryData implements Arrayable, JsonSerializable
{
    /**
     * @param  list<SwipeSummaryChipData>  $chips
     */
    public function __construct(
        public int $round,
        public int $totalSwipes,
        public string $headline,
        public array $chips,
        public int $skippedCount,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'round' => $this->round,
            'total_swipes' => $this->totalSwipes,
            'headline' => $this->headline,
            'chips' => array_map(static fn (SwipeSummaryChipData $chip): array => $chip->toArray(), $this->chips),
            'skipped_count' => $this->skippedCount,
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
