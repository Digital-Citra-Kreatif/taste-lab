<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum AttributeKind: string
{
    case Choice = 'choice';
    case Score = 'score';
    case Tag = 'tag';
    case Measured = 'measured';
}
