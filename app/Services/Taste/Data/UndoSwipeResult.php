<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class UndoSwipeResult implements Arrayable, JsonSerializable
{
    public function __construct(
        public string $undoneSwipeId,
        public ?string $restoredDesignId,
        public string $sessionStatus,
        public SwipeRoundData $round,
        public SwipeConfidenceData $confidence,
        public bool $canFinish,
        public bool $canUndo,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'undone_swipe_id' => $this->undoneSwipeId,
            'restored_design_id' => $this->restoredDesignId,
            'session_status' => $this->sessionStatus,
            'round' => $this->round->toArray(),
            'confidence' => $this->confidence->toArray(),
            'can_finish' => $this->canFinish,
            'can_undo' => $this->canUndo,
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
