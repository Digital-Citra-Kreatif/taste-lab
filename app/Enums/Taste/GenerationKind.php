<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum GenerationKind: string
{
    case Brief = 'brief';
    case Direction = 'direction';
    case Image = 'image';
}
