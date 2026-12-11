<?php

declare(strict_types=1);

namespace App\Services\Taste;

use App\Models\Taste\DesignCapture;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class CaptureMediaUrlResolver
{
    public function resolve(?DesignCapture $capture, string $variant): ?string
    {
        if ($capture === null) {
            return null;
        }

        $path = match ($variant) {
            'fold' => $capture->fold_path,
            'full' => $capture->full_path,
            'mobile' => $capture->mobile_path,
            'thumb' => $capture->thumb_path,
            default => null,
        };

        if (! is_string($path) || $path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/') || str_starts_with($path, 'data:')) {
            return $path;
        }

        $diskName = (string) config('taste.storage.disk', 'taste');

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk($diskName);

        try {
            if ($disk->providesTemporaryUrls()) {
                return $disk->temporaryUrl($path, now()->addHours(4));
            }
        } catch (Throwable) {
            // Fall through to plain disk URL when temporary URLs are unsupported (e.g. Storage::fake).
        }

        return $disk->url($path);
    }
}
