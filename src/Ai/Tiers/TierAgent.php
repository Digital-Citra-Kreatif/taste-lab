<?php

declare(strict_types=1);

namespace TasteLab\Ai\Tiers;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * Plain promptable agent used by TierClient for unstructured text/vision calls.
 */
class TierAgent implements Agent
{
    use Promptable;

    public function __construct(
        private readonly string $systemInstructions = '',
        private readonly int $timeoutSeconds = 60,
    ) {}

    public function instructions(): string
    {
        return $this->systemInstructions;
    }

    public function timeout(): int
    {
        return $this->timeoutSeconds;
    }
}
