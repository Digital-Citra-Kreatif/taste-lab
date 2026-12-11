<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum SourceKind: string
{
    case Gallery = 'gallery';
    case Own = 'own';
    case Manual = 'manual';
    case Search = 'search';
}
