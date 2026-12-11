<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum AttributeSource: string
{
    case Ai = 'ai';
    case Measured = 'measured';
    case Manual = 'manual';
}
