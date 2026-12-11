<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class RecordSwipeResult implements Arrayable, JsonSerializable
{
    public function __construct(
        public string $swipeId,
        public string $designId,
        public bool $idempotentReplay,
        public string $sessionStatus,
        public SwipeRoundData $round,
        public SwipeConfidenceData $confidence,
        public bool $canFinish,
        public bool $canUndo,
        public bool $roundJustCompleted,
        public bool $convergedNow,
        public bool $reachedCapNow,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'swipe_id' => $this->swipeId,
            'design_id' => $this->designId,
            'idempotent_replay' => $this->idempotentReplay,
            'session_status' => $this->sessionStatus,
            'round' => $this->round->toArray(),
            'confidence' => $this->confidence->toArray(),
            'can_finish' => $this->canFinish,
            'can_undo' => $this->canUndo,
            'round_just_completed' => $this->roundJustCompleted,
            'converged_now' => $this->convergedNow,
            'reached_cap_now' => $this->reachedCapNow,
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
