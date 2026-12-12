<?php

declare(strict_types=1);

namespace App\Enums\Taste;

/**
 * Observation kind for a taste_swipes row. Replaces the legacy
 * round = -1 convention for generation feedback, which broke on strict
 * MySQL (unsigned round) and sorted first on SQLite refits.
 */
enum SwipeKind: string
{
    case Swipe = 'swipe';
    case Generation = 'generation';
}
