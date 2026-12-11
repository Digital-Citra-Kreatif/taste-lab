<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum SessionStartMode: string
{
    case Blank = 'blank';
    case FromProject = 'from_project';
    case Continue = 'continue';
}
