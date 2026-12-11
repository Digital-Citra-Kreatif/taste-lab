<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum SwipeVerdict: string
{
    case Like = 'like';
    case SuperLike = 'super_like';
    case Dislike = 'dislike';
    case Skip = 'skip';
}
