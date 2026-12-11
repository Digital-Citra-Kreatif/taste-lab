<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers\Library;

use App\Models\Taste\DesignCapture;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves captured screenshots from the `taste` disk behind staff auth,
 * falling back to a branded SVG wireframe when seeded captures lack binaries.
 */
final class LibraryCapturePreviewController
{
    public function show(DesignCapture $capture, string $variant): Response|StreamedResponse
    {
        $path = match ($variant) {
            'fold' => $capture->fold_path,
            'full' => $capture->full_path,
            'mobile' => $capture->mobile_path,
            'thumb' => $capture->thumb_path ?? $capture->fold_path,
            default => null,
        };

        $diskName = (string) config('taste.storage.disk', 'taste');
        $disk = Storage::disk($diskName);

        if (is_string($path) && $path !== '' && $disk->exists($path)) {
            $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                'png' => 'image/png',
                'jpg', 'jpeg' => 'image/jpeg',
                'svg' => 'image/svg+xml',
                default => 'image/webp',
            };

            return $disk->response($path, null, [
                'Content-Type' => $mime,
                'Cache-Control' => 'private, max-age=3600',
            ]);
        }

        $capture->loadMissing('design');
        $svg = $this->renderPlaceholderSvg($capture, $variant);

        return response($svg, 200, [
            'Content-Type' => 'image/svg+xml; charset=UTF-8',
            'Cache-Control' => 'private, max-age=600',
        ]);
    }

    private function renderPlaceholderSvg(DesignCapture $capture, string $variant): string
    {
        $design = $capture->design;
        $siteName = $design !== null && $design->site_name !== null
            ? $design->site_name
            : (string) (parse_url($design !== null ? $design->url : '', PHP_URL_HOST) ?? 'Captured Site');
        $headline = $design !== null && $design->headline_summary !== null
            ? $design->headline_summary
            : 'Captured reference layout';

        $colors = $capture->branding['colors'] ?? [];
        $bg = $this->safeHex($colors['background'] ?? null, '#F5F2EC');
        $fg = $this->safeHex($colors['primary'] ?? null, '#18181B');
        $accent = $this->safeHex($colors['accent'] ?? null, '#9A3412');

        [$width, $height, $tag] = match ($variant) {
            'mobile' => [390, 844, '390×844 Mobile'],
            'full' => [720, 1440, 'Full page capture'],
            'thumb' => [480, 300, '480w Thumb'],
            default => [720, 450, '1440×900 Fold'],
        };

        $safeTitle = htmlspecialchars(mb_strimwidth($siteName, 0, 34, '…'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $safeHeadline = htmlspecialchars(mb_strimwidth($headline, 0, 62, '…'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $safeTag = htmlspecialchars($tag, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $pad = (int) round($width * 0.06);
        $contentW = $width - ($pad * 2);
        $heroY = (int) round($pad + 44);
        $heroH = $variant === 'mobile' ? 220 : 180;
        $barY = $heroY + $heroH + 24;

        $extraSections = '';
        if ($variant === 'full' || $variant === 'mobile') {
            for ($i = 0; $i < 3; $i++) {
                $sy = $barY + 60 + ($i * ($variant === 'full' ? 300 : 160));
                $sh = $variant === 'full' ? 240 : 120;
                $extraSections .= sprintf(
                    '<rect x="%d" y="%d" width="%d" height="%d" rx="8" fill="%s" fill-opacity="0.06" stroke="%s" stroke-opacity="0.14" />',
                    $pad,
                    $sy,
                    $contentW,
                    $sh,
                    $fg,
                    $fg,
                );
            }
        }

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {$width} {$height}" width="{$width}" height="{$height}">
  <rect width="{$width}" height="{$height}" fill="{$bg}" />
  <line x1="{$pad}" y1="{$pad}" x2="{$width}" y2="{$pad}" stroke="{$fg}" stroke-opacity="0.12" />
  <circle cx="{$pad}" cy="{$pad}" r="4" fill="{$accent}" />
  <text x="{$pad}" y="0" dx="14" dy="{$pad}" dominant-baseline="central" font-family="ui-sans-serif, system-ui, sans-serif" font-size="13" font-weight="600" fill="{$fg}">{$safeTitle}</text>
  <text x="{$contentW}" y="0" dx="{$pad}" dy="{$pad}" text-anchor="end" dominant-baseline="central" font-family="ui-monospace, monospace" font-size="10" fill="{$fg}" fill-opacity="0.55">{$safeTag}</text>
  <rect x="{$pad}" y="{$heroY}" width="{$contentW}" height="{$heroH}" rx="10" fill="{$fg}" fill-opacity="0.05" stroke="{$fg}" stroke-opacity="0.14" />
  <rect x="{$pad}" y="{$heroY}" width="6" height="{$heroH}" rx="3" fill="{$accent}" />
  <text x="{$pad}" y="{$heroY}" dx="22" dy="46" font-family="ui-sans-serif, system-ui, sans-serif" font-size="18" font-weight="600" fill="{$fg}">{$safeTitle}</text>
  <text x="{$pad}" y="{$heroY}" dx="22" dy="76" font-family="ui-sans-serif, system-ui, sans-serif" font-size="12" fill="{$fg}" fill-opacity="0.72">{$safeHeadline}</text>
  <rect x="{$pad}" y="{$barY}" width="110" height="28" rx="6" fill="{$accent}" fill-opacity="0.9" />
  <rect x="{$pad}" y="{$barY}" transform="translate(124,0)" width="96" height="28" rx="6" fill="none" stroke="{$fg}" stroke-opacity="0.25" />
  {$extraSections}
</svg>
SVG;
    }

    private function safeHex(mixed $value, string $fallback): string
    {
        if (is_string($value) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $value) === 1) {
            return $value;
        }

        return $fallback;
    }
}
