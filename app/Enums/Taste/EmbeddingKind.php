<?php

declare(strict_types=1);

namespace App\Enums\Taste;

enum EmbeddingKind: string
{
    case Image = 'image';
    case Text = 'text';
}
