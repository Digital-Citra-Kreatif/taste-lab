<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use GdImage;
use TasteLab\Curation\Exceptions\CurationException;

/**
 * Handles screenshot normalization, cropping, WebP/PNG encoding, thumbnails,
 * BlurHash generation, and pixel sampling for measurement (SPEC §6.4–6.5).
 */
final class ImageProcessor
{
    /**
     * Normalize a fold screenshot to 1440x900 and produce WebP, PNG, 480w thumb WebP, and BlurHash.
     *
     * @return array{webp: string, png: string, thumb_webp: string, blurhash: string, width: int, height: int}
     */
    public function processFold(string $rawBytes): array
    {
        $this->ensureMemoryHeadroom();

        $src = $this->decode($rawBytes);

        try {
            $normalized = $this->normalizeCanvas($src, 1440, 900);
        } finally {
            imagedestroy($src);
        }

        try {
            $width = imagesx($normalized);
            $height = imagesy($normalized);
            $webpQuality = (int) config('taste.curation.webp_quality', 82);
            $thumbWidth = max(64, (int) config('taste.curation.thumb_width', 480));

            $webp = $this->encodeWebp($normalized, $webpQuality);
            $png = $this->encodePng($normalized);
            $blurhash = BlurhashEncoder::encode($normalized);

            $thumbH = max(1, (int) round($height * ($thumbWidth / max(1, $width))));
            $thumb = imagecreatetruecolor($thumbWidth, $thumbH);
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
            imagecopyresampled($thumb, $normalized, 0, 0, 0, 0, $thumbWidth, $thumbH, $width, $height);

            try {
                $thumbWebp = $this->encodeWebp($thumb, $webpQuality);
            } finally {
                imagedestroy($thumb);
            }

            return [
                'webp' => $webp,
                'png' => $png,
                'thumb_webp' => $thumbWebp,
                'blurhash' => $blurhash,
                'width' => $width,
                'height' => $height,
            ];
        } finally {
            imagedestroy($normalized);
        }
    }

    /**
     * Normalize a full-page desktop (1440w, cap 12000px) or mobile (390w, cap 8000px) screenshot.
     *
     * @return array{webp: string, width: int, height: int, orig_height: int, truncated: bool}
     */
    public function processTall(string $rawBytes, int $targetWidth, int $maxHeight): array
    {
        $targetWidth = max(1, $targetWidth);
        $maxHeight = max(1, $maxHeight);

        if (extension_loaded('imagick')) {
            return $this->processTallWithImagick($rawBytes, $targetWidth, $maxHeight);
        }

        $this->ensureMemoryHeadroom();
        $src = $this->decode($rawBytes);

        try {
            $srcW = max(1, imagesx($src));
            $srcH = max(1, imagesy($src));

            if ($srcW !== $targetWidth) {
                $scaledH = max(1, (int) round($srcH * ($targetWidth / $srcW)));
                $outH = max(1, min($scaledH, $maxHeight));
                $working = imagecreatetruecolor($targetWidth, $outH);
                imagealphablending($working, false);
                imagesavealpha($working, true);

                $copySrcH = $scaledH > $maxHeight
                    ? max(1, (int) round($maxHeight * ($srcW / $targetWidth)))
                    : $srcH;

                imagecopyresampled($working, $src, 0, 0, 0, 0, $targetWidth, $outH, $srcW, $copySrcH);
                $origHeight = $scaledH;
                $truncated = $scaledH > $maxHeight;
            } elseif ($srcH > $maxHeight) {
                $working = imagecreatetruecolor($srcW, $maxHeight);
                imagealphablending($working, false);
                imagesavealpha($working, true);
                imagecopy($working, $src, 0, 0, 0, 0, $srcW, $maxHeight);
                $origHeight = $srcH;
                $truncated = true;
            } else {
                $working = $src;
                $origHeight = $srcH;
                $truncated = false;
            }
        } catch (\Throwable $e) {
            imagedestroy($src);
            throw $e;
        }

        if ($working !== $src) {
            imagedestroy($src);
        }

        try {
            $webpQuality = (int) config('taste.curation.webp_quality', 82);

            return [
                'webp' => $this->encodeWebp($working, $webpQuality),
                'width' => imagesx($working),
                'height' => imagesy($working),
                'orig_height' => $origHeight,
                'truncated' => $truncated,
            ];
        } finally {
            imagedestroy($working);
        }
    }

    /**
     * Crop a 1440x900 fold PNG from a full-page screenshot when the fold action was unavailable.
     */
    public function cropFoldFromFull(string $rawFullBytes): string
    {
        $this->ensureMemoryHeadroom();

        $src = $this->decode($rawFullBytes);

        try {
            $fold = $this->normalizeCanvas($src, 1440, 900);
        } finally {
            imagedestroy($src);
        }

        try {
            return $this->encodePng($fold);
        } finally {
            imagedestroy($fold);
        }
    }

    public function imageHeight(string $imageBytes): int
    {
        $info = @getimagesizefromstring($imageBytes);
        if (is_array($info) && $info[1] > 0) {
            return (int) $info[1];
        }

        $this->ensureMemoryHeadroom();
        $img = $this->decode($imageBytes);

        try {
            return imagesy($img);
        } finally {
            imagedestroy($img);
        }
    }

    /**
     * Downsample an image into a compact RGB pixel grid for palette and edge/variance measurements.
     *
     * @return array{pixels: list<array{int, int, int}>, width: int, height: int}
     */
    public function sampleRgbPixels(string $imageBytes, int $sampleWidth = 144, int $sampleHeight = 90): array
    {
        $this->ensureMemoryHeadroom();
        $sampleWidth = max(1, $sampleWidth);
        $sampleHeight = max(1, $sampleHeight);
        $src = $this->decode($imageBytes);

        $sample = imagecreatetruecolor($sampleWidth, $sampleHeight);

        try {
            imagecopyresampled($sample, $src, 0, 0, 0, 0, $sampleWidth, $sampleHeight, max(1, imagesx($src)), max(1, imagesy($src)));
        } finally {
            imagedestroy($src);
        }

        $pixels = [];
        try {
            for ($y = 0; $y < $sampleHeight; $y++) {
                for ($x = 0; $x < $sampleWidth; $x++) {
                    $rgb = imagecolorat($sample, $x, $y);
                    $pixels[] = [
                        ($rgb >> 16) & 0xFF,
                        ($rgb >> 8) & 0xFF,
                        $rgb & 0xFF,
                    ];
                }
            }
        } finally {
            imagedestroy($sample);
        }

        return [
            'pixels' => $pixels,
            'width' => $sampleWidth,
            'height' => $sampleHeight,
        ];
    }

    private function normalizeCanvas(GdImage $src, int $targetWidth, int $maxHeight): GdImage
    {
        $targetWidth = max(1, $targetWidth);
        $maxHeight = max(1, $maxHeight);
        $srcW = max(1, imagesx($src));
        $srcH = max(1, imagesy($src));

        if ($srcW === $targetWidth && $srcH <= $maxHeight) {
            $copy = imagecreatetruecolor($srcW, $srcH);
            imagealphablending($copy, false);
            imagesavealpha($copy, true);
            imagecopy($copy, $src, 0, 0, 0, 0, $srcW, $srcH);

            return $copy;
        }

        $scaledH = $srcW === $targetWidth
            ? $srcH
            : max(1, (int) round($srcH * ($targetWidth / $srcW)));
        $outH = max(1, min($maxHeight, $scaledH));
        $copySrcH = $srcW === $targetWidth
            ? $outH
            : min($srcH, max(1, (int) round($outH * ($srcW / $targetWidth))));

        $dst = imagecreatetruecolor($targetWidth, $outH);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetWidth, $outH, $srcW, $copySrcH);

        return $dst;
    }

    private function decode(string $bytes): GdImage
    {
        $img = @imagecreatefromstring($bytes);

        if (! $img instanceof GdImage) {
            throw new CurationException('Unable to decode screenshot image bytes.');
        }

        if (! imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }

        return $img;
    }

    /**
     * Use native Imagick C-heap processing for tall full-page screenshots to avoid PHP memory exhaustion.
     *
     * @return array{webp: string, width: int, height: int, orig_height: int, truncated: bool}
     */
    private function processTallWithImagick(string $rawBytes, int $targetWidth, int $maxHeight): array
    {
        $imagick = new \Imagick;

        try {
            $imagick->readImageBlob($rawBytes);
            $srcW = max(1, $imagick->getImageWidth());
            $srcH = max(1, $imagick->getImageHeight());

            if ($srcW !== $targetWidth) {
                $scaledH = max(1, (int) round($srcH * ($targetWidth / $srcW)));
                $origHeight = $scaledH;
                $truncated = $scaledH > $maxHeight;

                if ($truncated) {
                    $cropSrcH = max(1, (int) round($maxHeight * ($srcW / $targetWidth)));
                    $imagick->cropImage($srcW, $cropSrcH, 0, 0);
                    $imagick->setImagePage(0, 0, 0, 0);
                    $imagick->resizeImage($targetWidth, $maxHeight, \Imagick::FILTER_LANCZOS, 1);
                } else {
                    $imagick->resizeImage($targetWidth, $scaledH, \Imagick::FILTER_LANCZOS, 1);
                }
            } else {
                $origHeight = $srcH;
                $truncated = $srcH > $maxHeight;

                if ($truncated) {
                    $imagick->cropImage($srcW, $maxHeight, 0, 0);
                    $imagick->setImagePage(0, 0, 0, 0);
                }
            }

            $webpQuality = max(1, min(100, (int) config('taste.curation.webp_quality', 82)));
            $imagick->setImageFormat('webp');
            $imagick->setImageCompressionQuality($webpQuality);
            $webp = $imagick->getImageBlob();

            if ($webp === '') {
                throw new CurationException('Failed to encode WebP screenshot via Imagick.');
            }

            return [
                'webp' => $webp,
                'width' => $imagick->getImageWidth(),
                'height' => $imagick->getImageHeight(),
                'orig_height' => $origHeight,
                'truncated' => $truncated,
            ];
        } catch (\ImagickException $e) {
            throw new CurationException("Imagick failed processing tall screenshot: {$e->getMessage()}", 0, $e);
        } finally {
            $imagick->clear();
            $imagick->destroy();
        }
    }

    private function encodeWebp(GdImage $image, int $quality): string
    {
        ob_start();
        $ok = imagewebp($image, null, max(1, min(100, $quality)));
        $output = ob_get_clean();

        if (! $ok || ! is_string($output) || $output === '') {
            throw new CurationException('Failed to encode WebP screenshot.');
        }

        return $output;
    }

    private function encodePng(GdImage $image): string
    {
        ob_start();
        $ok = imagepng($image, null, 6);
        $output = ob_get_clean();

        if (! $ok || ! is_string($output) || $output === '') {
            throw new CurationException('Failed to encode PNG screenshot.');
        }

        return $output;
    }

    private function ensureMemoryHeadroom(): void
    {
        $limit = ini_get('memory_limit');
        if ($limit === '-1' || $limit === '') {
            return;
        }

        $bytes = $this->parseBytes($limit);
        if ($bytes > 0 && $bytes < 1024 * 1024 * 1024) {
            @ini_set('memory_limit', '1024M');
        }
    }

    private function parseBytes(string $val): int
    {
        $val = trim($val);
        if ($val === '') {
            return 0;
        }

        $last = strtolower($val[strlen($val) - 1]);
        $num = (int) $val;

        return match ($last) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => $num,
        };
    }
}
