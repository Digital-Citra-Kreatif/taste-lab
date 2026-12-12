<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class SwipeNextResponse implements Arrayable, JsonSerializable
{
    /**
     * @param  list<SwipeCardData>  $prefetch
     * @param  array<string, mixed>  $telemetry
     */
    public function __construct(
        public string $sessionId,
        public string $sessionStatus,
        public SwipeRoundData $round,
        public SwipeConfidenceData $confidence,
        public bool $canFinish,
        public bool $canUndo,
        public bool $hideSource,
        public bool $emptyLibrary,
        public bool $exhaustedLibrary,
        public ?SwipeCardData $card,
        public array $prefetch,
        public ?SwipeSummaryData $roundSummary = null,
        public array $telemetry = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'session_id' => $this->sessionId,
            'session_status' => $this->sessionStatus,
            'round' => $this->round->toArray(),
            'confidence' => $this->confidence->toArray(),
            'can_finish' => $this->canFinish,
            'can_undo' => $this->canUndo,
            'hide_source' => $this->hideSource,
            'empty_library' => $this->emptyLibrary,
            'exhausted_library' => $this->exhaustedLibrary,
            'card' => $this->card?->toArray(),
            'prefetch' => array_map(static fn (SwipeCardData $card): array => $card->toArray(), $this->prefetch),
            'round_summary' => $this->roundSummary?->toArray(),
            'telemetry' => $this->telemetry,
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
