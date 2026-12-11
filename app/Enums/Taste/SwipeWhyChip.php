<?php

declare(strict_types=1);

namespace App\Enums\Taste;

/**
 * Post-verdict "why" chip tags from SPEC §7.1.
 */
enum SwipeWhyChip: string
{
    case Layout = 'layout';
    case Typography = 'typography';
    case Colours = 'colours';
    case Imagery = 'imagery';
    case Spacing = 'spacing';
    case Mood = 'mood';
    case Details = 'details';
    case TooBusy = 'too_busy';
    case TooPlain = 'too_plain';
    case FeelsDated = 'feels_dated';
    case FeelsGeneric = 'feels_generic';

    public function label(): string
    {
        return match ($this) {
            self::Layout => 'Layout',
            self::Typography => 'Typography',
            self::Colours => 'Colours',
            self::Imagery => 'Imagery',
            self::Spacing => 'Spacing',
            self::Mood => 'Mood',
            self::Details => 'Details',
            self::TooBusy => 'Too busy',
            self::TooPlain => 'Too plain',
            self::FeelsDated => 'Feels dated',
            self::FeelsGeneric => 'Feels generic',
        };
    }

    public function category(): string
    {
        return match ($this) {
            self::TooBusy, self::TooPlain, self::FeelsDated, self::FeelsGeneric => 'critique',
            default => 'aspect',
        };
    }

    /**
     * @return list<array{key: string, label: string, category: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $chip): array => [
                'key' => $chip->value,
                'label' => $chip->label(),
                'category' => $chip->category(),
            ],
            self::cases(),
        );
    }
}
