<?php

declare(strict_types=1);

namespace App\Services\Taste\Create\Rendering;

use App\Services\Taste\Create\HtmlDirectionValidator;
use RuntimeException;
use Spatie\Browsershot\Browsershot;

/**
 * Real renderer via spatie/browsershot (Puppeteer/Chromium) at the same
 * viewports as curator captures (SPEC §6.4).
 *
 * The generated HTML is treated as untrusted: it must pass the parsed
 * static allowlist first, then Chromium runs with JavaScript disabled
 * and request interception that aborts every non-local/non-data request
 * (remote http/https/ws/wss/ftp loads; Browsershot also blocks local
 * file subresources for HTML set via setHtml). Per-render timeouts and
 * HTML/screenshot size limits bound runaway pages.
 */
final class BrowsershotDirectionRenderer implements DirectionRenderer
{
    public function __construct(
        private readonly HtmlDirectionValidator $validator = new HtmlDirectionValidator,
    ) {}

    public function render(string $htmlPath, string $outputDirectory): array
    {
        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0775, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException(sprintf('Cannot create screenshot directory [%s].', $outputDirectory));
        }

        $renderConfig = (array) config('taste.create.render', []);
        $foldViewport = (array) ($renderConfig['fold'] ?? ['width' => 1440, 'height' => 900]);
        $fullViewport = (array) ($renderConfig['full'] ?? ['width' => 1440]);
        $mobileViewport = (array) ($renderConfig['mobile'] ?? ['width' => 390, 'height' => 844]);
        $maxWidth = max(1, (int) ($renderConfig['max_width'] ?? 1920));
        $maxHeight = max(1, (int) ($renderConfig['max_height'] ?? 1200));
        $maxHtmlBytes = max(1, (int) ($renderConfig['max_html_bytes'] ?? 2000000));
        $maxScreenshotBytes = max(1, (int) ($renderConfig['max_screenshot_bytes'] ?? 25000000));

        $foldWidth = min($maxWidth, max(1, (int) ($foldViewport['width'] ?? 1440)));
        $foldHeight = min($maxHeight, max(1, (int) ($foldViewport['height'] ?? 900)));
        $fullWidth = min($maxWidth, max(1, (int) ($fullViewport['width'] ?? 1440)));
        $mobileWidth = min($maxWidth, max(1, (int) ($mobileViewport['width'] ?? 390)));
        $mobileHeight = min($maxHeight, max(1, (int) ($mobileViewport['height'] ?? 844)));

        $fold = $outputDirectory.'/fold.png';
        $full = $outputDirectory.'/full.png';
        $mobile = $outputDirectory.'/mobile.png';

        $html = is_file($htmlPath) ? (string) file_get_contents($htmlPath) : '';

        if ($html === '') {
            throw new RuntimeException(sprintf('Direction HTML not found at [%s].', $htmlPath));
        }

        if (strlen($html) > $maxHtmlBytes) {
            throw new RuntimeException(sprintf('Direction HTML exceeds the %d byte render limit.', $maxHtmlBytes));
        }

        $errors = $this->validator->validate($html);

        if ($errors !== []) {
            throw new RuntimeException('Direction HTML failed static validation before rendering: '.implode(' | ', $errors));
        }

        try {
            $this->makeBrowsershot($html, $foldWidth, $foldHeight, false)->save($fold);
            $this->assertScreenshotWithinLimit($fold, $maxScreenshotBytes);

            $this->makeBrowsershot($html, $fullWidth, $foldHeight, true)->save($full);
            $this->assertScreenshotWithinLimit($full, $maxScreenshotBytes);

            $this->makeBrowsershot($html, $mobileWidth, $mobileHeight, true)->save($mobile);
            $this->assertScreenshotWithinLimit($mobile, $maxScreenshotBytes);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new RuntimeException('Browsershot failed to render direction: '.$e->getMessage(), previous: $e);
        }

        return ['fold' => $fold, 'full' => $full, 'mobile' => $mobile];
    }

    private function makeBrowsershot(string $html, int $width, int $height, bool $fullPage): Browsershot
    {
        $timeout = max(1, (int) config('taste.create.render.timeout_seconds', 30));

        $browsershot = (new Browsershot)
            ->setHtml($html)
            ->disableJavascript()
            ->allowLocalFileAccess(false)
            ->blockUrls(['http://', 'https://', 'ws://', 'wss://', 'ftp://'])
            ->timeout($timeout)
            ->windowSize(max(1, $width), max(1, $height))
            ->addChromiumArguments(['--disable-dev-shm-usage']);

        if ($fullPage) {
            $browsershot->fullPage();
        }

        return $browsershot;
    }

    private function assertScreenshotWithinLimit(string $path, int $maxBytes): void
    {
        $size = is_file($path) ? filesize($path) : false;

        if ($size === false) {
            throw new RuntimeException(sprintf('Direction screenshot was not created at [%s].', $path));
        }

        if ($size > $maxBytes) {
            @unlink($path);

            throw new RuntimeException(sprintf('Direction screenshot exceeds the %d byte render limit.', $maxBytes));
        }
    }
}
