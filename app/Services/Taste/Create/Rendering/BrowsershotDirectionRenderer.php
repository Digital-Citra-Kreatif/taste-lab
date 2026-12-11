<?php

declare(strict_types=1);

namespace App\Services\Taste\Create\Rendering;

use RuntimeException;
use Spatie\Browsershot\Browsershot;

/**
 * Real renderer via spatie/browsershot (Puppeteer/Chromium) at the same
 * viewports as curator captures (SPEC §6.4).
 */
final class BrowsershotDirectionRenderer implements DirectionRenderer
{
    public function render(string $htmlPath, string $outputDirectory): array
    {
        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0775, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException(sprintf('Cannot create screenshot directory [%s].', $outputDirectory));
        }

        $foldViewport = config('taste.create.render.fold', ['width' => 1440, 'height' => 900]);
        $fullViewport = config('taste.create.render.full', ['width' => 1440]);
        $mobileViewport = config('taste.create.render.mobile', ['width' => 390, 'height' => 844]);

        $fold = $outputDirectory.'/fold.png';
        $full = $outputDirectory.'/full.png';
        $mobile = $outputDirectory.'/mobile.png';

        $html = is_file($htmlPath) ? (string) file_get_contents($htmlPath) : '';

        if ($html === '') {
            throw new RuntimeException(sprintf('Direction HTML not found at [%s].', $htmlPath));
        }

        try {
            new Browsershot()
                ->setHtml($html)
                ->windowSize((int) $foldViewport['width'], (int) $foldViewport['height'])
                ->save($fold);

            new Browsershot()
                ->setHtml($html)
                ->windowSize((int) $fullViewport['width'], (int) ($foldViewport['height'] ?? 900))
                ->fullPage()
                ->save($full);

            new Browsershot()
                ->setHtml($html)
                ->windowSize((int) $mobileViewport['width'], (int) $mobileViewport['height'])
                ->fullPage()
                ->save($mobile);
        } catch (\Throwable $e) {
            throw new RuntimeException('Browsershot failed to render direction: '.$e->getMessage(), previous: $e);
        }

        return ['fold' => $fold, 'full' => $full, 'mobile' => $mobile];
    }
}
