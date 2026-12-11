<?php

declare(strict_types=1);

namespace App\Services\Taste\Data;

use App\Enums\Taste\SwipeVerdict;

final readonly class RecordSwipeInput
{
    /**
     * @param  list<string>  $chips
     */
    public function __construct(
        public string $designId,
        public SwipeVerdict $verdict,
        public array $chips,
        public ?string $comment,
        public ?int $dwellMs,
        public bool $expanded,
        public bool $viewedMobile,
        public string $idempotencyKey,
    ) {}
}
