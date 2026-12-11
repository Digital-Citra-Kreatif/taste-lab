<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum SessionStatus: string
{
    case Running = 'running';
    case Concluded = 'concluded';
    case Archived = 'archived';

    public function isActive(): bool
    {
        return $this !== self::Archived;
    }
}
