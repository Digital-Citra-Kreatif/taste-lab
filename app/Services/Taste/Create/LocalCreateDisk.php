<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use RuntimeException;

/**
 * Create (v1) renders and packages directions through local filesystem
 * paths, so the taste disk must be a local disk. Remote disks (S3 etc.)
 * fail fast with a clear message instead of producing broken renders
 * or ZIPs from object keys that are not local files.
 */
final class LocalCreateDisk
{
    public static function assertLocal(): string
    {
        $disk = (string) config('taste.storage.disk', 'taste');
        $driver = config(sprintf('filesystems.disks.%s.driver', $disk));

        if ($driver !== 'local') {
            throw new RuntimeException(sprintf(
                'Create storage is local-only in v1: taste disk [%s] uses driver [%s]. Set TASTE_DISK_DRIVER=local (and a local TASTE_STORAGE_DISK) to run Create.',
                $disk,
                is_string($driver) && $driver !== '' ? $driver : 'unconfigured',
            ));
        }

        return $disk;
    }
}
