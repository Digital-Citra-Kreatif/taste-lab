<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum ProfileStatus: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case Superseded = 'superseded';
}
