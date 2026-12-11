<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum DesignStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Review = 'review';
    case Published = 'published';
    case Rejected = 'rejected';
    case Duplicate = 'duplicate';
}
