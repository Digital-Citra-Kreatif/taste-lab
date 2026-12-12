<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @implements Arrayable<string, mixed>
 */
final readonly class FinishSessionResult implements Arrayable, JsonSerializable
{
    public function __construct(
        public string $sessionId,
        public string $sessionStatus,
        public ?string $concludedAt,
        public int $totalSwipes,
        public SwipeConfidenceData $confidence,
        public string $profileUrl,
        public ?string $stopReason = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'session_id' => $this->sessionId,
            'session_status' => $this->sessionStatus,
            'concluded_at' => $this->concludedAt,
            'total_swipes' => $this->totalSwipes,
            'confidence' => $this->confidence->toArray(),
            'profile_url' => $this->profileUrl,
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
