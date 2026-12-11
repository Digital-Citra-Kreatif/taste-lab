<?php

declare(strict_types=1);

namespace App\Services\Taste\Create\Rendering;

use RuntimeException;

/**
 * Test renderer: writes deterministic placeholder PNGs so the create
 * pipeline can be exercised without Chromium. Bind in tests instead of
 * BrowsershotDirectionRenderer.
 */
final class FakeDirectionRenderer implements DirectionRenderer
{
    public function render(string $htmlPath, string $outputDirectory): array
    {
        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0775, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException(sprintf('Cannot create screenshot directory [%s].', $outputDirectory));
        }

        $html = is_file($htmlPath) ? (string) file_get_contents($htmlPath) : '';
        $seed = abs(crc32($html)) % 200 + 30;

        $fold = $outputDirectory.'/fold.png';
        $full = $outputDirectory.'/full.png';
        $mobile = $outputDirectory.'/mobile.png';

        file_put_contents($fold, self::pngBytes(1440, 900, $seed));
        file_put_contents($full, self::pngBytes(1440, 1200, $seed + 1));
        file_put_contents($mobile, self::pngBytes(390, 844, $seed + 2));

        return ['fold' => $fold, 'full' => $full, 'mobile' => $mobile];
    }

    private static function pngBytes(int $width, int $height, int $shade): string
    {
        $width = max(1, $width);
        $height = max(1, $height);
        $shade = max(0, min(200, $shade));
        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, $shade, $shade + 10, $shade + 20);

        if ($bg !== false) {
            imagefill($img, 0, 0, $bg);
        }
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }
}
