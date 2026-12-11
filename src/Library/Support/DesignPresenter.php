<?php

declare(strict_types=1);

namespace TasteLab\Library\Support;

use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use Illuminate\Support\Str;

/**
 * Presentation helpers shared across Library controllers.
 */
final class DesignPresenter
{
    public static function captureUrl(?string $captureId, string $variant): ?string
    {
        if ($captureId === null || $captureId === '') {
            return null;
        }

        return route('sunrice.admin.taste.library.captures.show', [
            'capture' => $captureId,
            'variant' => $variant,
        ]);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function statusOptions(): array
    {
        return array_map(
            static fn (DesignStatus $status): array => [
                'value' => $status->value,
                'label' => match ($status) {
                    DesignStatus::Pending => 'Pending',
                    DesignStatus::Processing => 'Processing',
                    DesignStatus::Review => 'Review',
                    DesignStatus::Published => 'Published',
                    DesignStatus::Rejected => 'Rejected',
                    DesignStatus::Duplicate => 'Duplicate',
                },
            ],
            DesignStatus::cases(),
        );
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function sourceKindOptions(): array
    {
        return array_map(
            static fn (SourceKind $kind): array => [
                'value' => $kind->value,
                'label' => match ($kind) {
                    SourceKind::Gallery => 'Gallery',
                    SourceKind::Own => 'Own work',
                    SourceKind::Manual => 'Manual',
                    SourceKind::Search => 'Search',
                },
            ],
            SourceKind::cases(),
        );
    }

    /**
     * @param  array<string, array<string, string>>  $optionLabels
     * @return array<string, mixed>
     */
    public static function toCard(Design $design, int $taxonomyVersion, array $optionLabels = []): array
    {
        $capture = $design->currentCapture;
        $captureId = $capture?->id;

        /** @var array<string, array<string, DesignAttribute>> $byKey */
        $byKey = [];
        $hasManualOverrides = false;

        foreach ($design->attributes as $attr) {
            if ($attr->taxonomy_version !== $taxonomyVersion) {
                continue;
            }
            if ($attr->source === AttributeSource::Manual) {
                $hasManualOverrides = true;
            }
            $byKey[$attr->attribute_key][$attr->source->value] = $attr;
        }

        $summaryTags = [];
        foreach (['visual_style', 'layout', 'color_mode'] as $key) {
            $attr = $byKey[$key][AttributeSource::Manual->value]
                ?? $byKey[$key][AttributeSource::Ai->value]
                ?? null;

            if ($attr === null || $attr->value === null) {
                continue;
            }

            $label = $optionLabels[$key][$attr->value] ?? Str::headline(str_replace('_', ' ', $attr->value));
            $summaryTags[] = [
                'key' => $key,
                'value' => $attr->value,
                'label' => $label,
                'source' => $attr->source->value,
            ];
        }

        $densityAttr = $byKey['density'][AttributeSource::Manual->value]
            ?? $byKey['density'][AttributeSource::Ai->value]
            ?? null;

        return [
            'id' => $design->id,
            'url' => $design->url,
            'host' => (string) (parse_url($design->url, PHP_URL_HOST) ?? $design->url),
            'site_name' => $design->site_name ?? (string) (parse_url($design->url, PHP_URL_HOST) ?? $design->url),
            'status' => $design->status->value,
            'source' => $design->source !== null ? [
                'id' => $design->source->id,
                'name' => $design->source->name,
                'kind' => $design->source->kind->value,
            ] : null,
            'source_kind' => $design->source_kind?->value,
            'industry' => $design->industry,
            'industry_label' => $design->industry !== null
                ? ($optionLabels['industry'][$design->industry] ?? Str::headline(str_replace('_', ' ', $design->industry)))
                : null,
            'headline_summary' => $design->headline_summary,
            'quality' => $design->quality,
            'captured_at' => $capture?->captured_at?->toIso8601String(),
            'created_at' => $design->created_at?->toIso8601String(),
            'thumb_url' => self::captureUrl($captureId, 'thumb'),
            'fold_url' => self::captureUrl($captureId, 'fold'),
            'mobile_url' => self::captureUrl($captureId, 'mobile'),
            'full_url' => self::captureUrl($captureId, 'full'),
            'blurhash' => $capture?->blurhash,
            'bg_color' => self::backgroundHex($capture),
            'summary_tags' => $summaryTags,
            'density' => $densityAttr?->value,
            'has_manual_overrides' => $hasManualOverrides || (bool) ($design->getAttribute('has_manual_overrides') ?? false),
        ];
    }

    public static function backgroundHex(?DesignCapture $capture): string
    {
        $bg = $capture?->branding['colors']['background'] ?? null;

        if (is_string($bg) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $bg) === 1) {
            return $bg;
        }

        return '#f4f2ee';
    }
}
