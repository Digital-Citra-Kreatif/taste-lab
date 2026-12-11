<?php

declare(strict_types=1);

namespace TasteLab\Ai\Support;

use GdImage;
use InvalidArgumentException;
use RuntimeException;
use TasteLab\Decisions\State\ImageInput;

/**
 * Converts WebP images (data URLs, local file paths, or raw bytes) to PNG or JPEG.
 * Required because the Decisions API (Jev) rejects WebP inputs (SPEC §6.4).
 */
final class ImageFormatConverter
{
    /**
     * Convert a WebP data URL or local WebP file path to a PNG/JPEG data URL.
     * Non-WebP inputs (PNG/JPEG/GIF/HTTP URLs) are returned unchanged.
     */
    public static function ensureSupportedInput(string $image, string $targetFormat = 'png', int $jpegQuality = 90): string
    {
        if (str_starts_with($image, 'data:')) {
            if (! self::isWebpDataUrl($image)) {
                return $image;
            }

            if (preg_match('/^data:image\/webp;base64,(.+)$/si', $image, $matches) !== 1) {
                throw new InvalidArgumentException('Invalid WebP base64 data URL.');
            }

            $raw = base64_decode(preg_replace('/\s+/', '', $matches[1]) ?? '', true);
            if ($raw === false || $raw === '') {
                throw new InvalidArgumentException('WebP data URL contains invalid base64 content.');
            }

            return self::toDataUrl(self::convertWebpBytes($raw, $targetFormat, $jpegQuality), $targetFormat);
        }

        if (str_starts_with($image, 'http://') || str_starts_with($image, 'https://')) {
            return $image;
        }

        if (! is_file($image) || ! is_readable($image)) {
            throw new InvalidArgumentException("Vision image path does not exist: [{$image}].");
        }

        $contents = file_get_contents($image);
        if ($contents === false || $contents === '') {
            throw new InvalidArgumentException("Vision image file is empty: [{$image}].");
        }

        if (! self::isWebpBytes($contents) && strtolower(pathinfo($image, PATHINFO_EXTENSION)) !== 'webp') {
            return $image;
        }

        return self::toDataUrl(self::convertWebpBytes($contents, $targetFormat, $jpegQuality), $targetFormat);
    }

    /**
     * Convert a Decisions ImageInput containing WebP data to PNG/JPEG.
     */
    public static function convertImageInput(ImageInput $input, string $targetFormat = 'png', int $jpegQuality = 90): ImageInput
    {
        if (! $input->isDataUrl() || ! self::isWebpDataUrl($input->url)) {
            return $input;
        }

        $converted = self::ensureSupportedInput($input->url, $targetFormat, $jpegQuality);

        return ImageInput::fromDataUrl($converted, $input->detail);
    }

    /**
     * Convert raw WebP bytes into PNG or JPEG binary bytes.
     */
    public static function convertWebpBytes(string $webpBytes, string $targetFormat = 'png', int $jpegQuality = 90): string
    {
        $format = strtolower($targetFormat);
        if (! in_array($format, ['png', 'jpg', 'jpeg'], true)) {
            throw new InvalidArgumentException("Unsupported target image format [{$targetFormat}]. Use png or jpeg.");
        }

        if (! function_exists('imagecreatefromstring')) {
            throw new RuntimeException('PHP GD extension is required to convert WebP images.');
        }

        $gdImage = @imagecreatefromstring($webpBytes);
        if (! $gdImage instanceof GdImage) {
            throw new InvalidArgumentException('Unable to decode WebP image bytes.');
        }

        try {
            if ($format === 'png') {
                imagealphablending($gdImage, false);
                imagesavealpha($gdImage, true);
            }

            ob_start();
            $encoded = $format === 'png'
                ? imagepng($gdImage)
                : imagejpeg($gdImage, null, max(1, min(100, $jpegQuality)));
            $output = ob_get_clean();

            if (! $encoded || ! is_string($output) || $output === '') {
                throw new RuntimeException("Failed to encode converted image as [{$format}].");
            }

            return $output;
        } finally {
            imagedestroy($gdImage);
        }
    }

    public static function toDataUrl(string $bytes, string $format = 'png'): string
    {
        $mime = strtolower($format) === 'png' ? 'image/png' : 'image/jpeg';

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    public static function isWebpDataUrl(string $url): bool
    {
        return preg_match('/^data:image\/webp;base64,/i', $url) === 1;
    }

    public static function isWebpBytes(string $bytes): bool
    {
        return strlen($bytes) >= 12
            && substr($bytes, 0, 4) === 'RIFF'
            && substr($bytes, 8, 4) === 'WEBP';
    }
}
