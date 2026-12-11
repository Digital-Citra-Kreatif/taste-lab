<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum ProjectStatus: string
{
    case Draft = 'draft';
    case Evaluating = 'evaluating';
    case Profiled = 'profiled';
    case Designing = 'designing';
    case Done = 'done';
}
