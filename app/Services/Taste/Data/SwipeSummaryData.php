<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * Round-break summary: two concrete findings, one open question, and
 * the purpose of the next round (draft-at-30 flow).
 *
 * @implements Arrayable<string, mixed>
 */
final readonly class SwipeSummaryData implements Arrayable, JsonSerializable
{
    /**
     * @param  list<SwipeSummaryChipData>  $chips
     * @param  list<string>  $findings
     */
    public function __construct(
        public int $round,
        public int $totalSwipes,
        public string $headline,
        public array $chips,
        public int $skippedCount,
        public array $findings = [],
        public ?string $openQuestion = null,
        public ?string $nextRoundPurpose = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $findings = $this->findings !== []
            ? $this->findings
            : array_values(array_map(
                static fn (SwipeSummaryChipData $chip): string => $chip->label,
                array_filter($this->chips, static fn (SwipeSummaryChipData $chip): bool => $chip->kind === 'like' || $chip->kind === 'dislike'),
            ));

        $unclear = null;
        foreach ($this->chips as $chip) {
            if ($chip->kind === 'unclear') {
                $unclear = $chip->label;
                break;
            }
        }

        return [
            'round' => $this->round,
            'total_swipes' => $this->totalSwipes,
            'headline' => $this->headline,
            'chips' => array_map(static fn (SwipeSummaryChipData $chip): array => $chip->toArray(), $this->chips),
            'skipped_count' => $this->skippedCount,
            'findings' => array_slice($findings, 0, 2),
            'open_question' => $this->openQuestion ?? $unclear,
            'next_round_purpose' => $this->nextRoundPurpose ?? 'Probe the still-unresolved groups, then confirm the settled ones.',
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
