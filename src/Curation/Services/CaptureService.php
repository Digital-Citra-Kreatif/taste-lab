<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use App\Enums\Taste\DesignStatus;
use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use TasteLab\Curation\Exceptions\CurationException;
use TasteLab\Curation\Firecrawl\FirecrawlClient;

/**
 * Captures a design via Firecrawl and persists WebP/PNG screenshots, thumbnails,
 * BlurHash, gzipped HTML, and branding JSON onto the taste disk (SPEC §6.4).
 */
final class CaptureService
{
    public function __construct(
        private readonly FirecrawlClient $firecrawl,
        private readonly ImageProcessor $images,
    ) {}

    public function capture(Design $design, bool $force = false): DesignCapture
    {
        if (! $force && $this->hasFreshCapture($design)) {
            /** @var DesignCapture $existing */
            $existing = $design->currentCapture;

            return $existing;
        }

        // Credit floor: never spend Firecrawl credits below the configured
        // floor. Unknown usage (null) does not block.
        $this->firecrawl->assertCreditsAboveFloor();

        $result = $this->firecrawl->scrapeForCapture($design->url, related: $design);

        $foldRaw = $result->foldScreenshotSource !== null
            ? $this->firecrawl->downloadBinary($result->foldScreenshotSource)
            : null;
        $fullRaw = $result->fullScreenshotSource !== null
            ? $this->firecrawl->downloadBinary($result->fullScreenshotSource)
            : null;
        $mobileRaw = $result->mobileScreenshotSource !== null
            ? $this->firecrawl->downloadBinary($result->mobileScreenshotSource)
            : null;

        if ($foldRaw === null && $fullRaw === null) {
            throw new CurationException("Firecrawl returned no screenshots for [{$design->url}].");
        }

        if ($foldRaw === null) {
            $foldRaw = $this->images->cropFoldFromFull((string) $fullRaw);
        }
        if ($fullRaw === null) {
            $fullRaw = $foldRaw;
        }

        $fold = $this->images->processFold($foldRaw);
        unset($foldRaw);

        $fullMaxHeight = (int) config('taste.curation.full_max_height', 12000);
        $full = $this->images->processTall($fullRaw, 1440, $fullMaxHeight);
        unset($fullRaw);

        $mobile = null;
        if ($mobileRaw !== null) {
            $mobileMaxHeight = (int) config('taste.curation.mobile_max_height', 8000);
            $mobile = $this->images->processTall($mobileRaw, 390, $mobileMaxHeight);
            unset($mobileRaw);
        }

        $captureId = strtolower((string) Str::ulid());
        $baseDir = "captures/{$design->id}/{$captureId}";
        $diskName = (string) config('taste.storage.disk', 'taste');
        $disk = Storage::disk($diskName);

        $foldPath = "{$baseDir}/fold.webp";
        $foldPngPath = "{$baseDir}/fold.png";
        $fullPath = "{$baseDir}/full.webp";
        $mobilePath = null;
        $thumbPath = "{$baseDir}/thumb.webp";
        $htmlPath = "{$baseDir}/raw.html.gz";

        $disk->put($foldPath, $fold['webp']);
        $disk->put($foldPngPath, $fold['png']);
        $disk->put($fullPath, $full['webp']);
        $disk->put($thumbPath, $fold['thumb_webp']);

        if ($mobile !== null) {
            $mobilePath = "{$baseDir}/mobile.webp";
            $disk->put($mobilePath, $mobile['webp']);
        }

        $compressedHtml = gzencode($result->rawHtml, 6);
        $disk->put($htmlPath, is_string($compressedHtml) ? $compressedHtml : $result->rawHtml);

        $capture = new DesignCapture;
        $capture->id = $captureId;
        $capture->design_id = $design->id;
        $capture->captured_at = now();
        $capture->fold_path = $foldPath;
        $capture->full_path = $fullPath;
        $capture->mobile_path = $mobilePath;
        $capture->thumb_path = $thumbPath;
        $capture->blurhash = $fold['blurhash'];
        $capture->html_path = $htmlPath;
        $capture->branding = $result->branding;
        $capture->full_truncated = $full['truncated'];
        $capture->firecrawl_meta = [
            'statusCode' => $result->metadata['statusCode'] ?? null,
            'title' => $result->metadata['title'] ?? null,
            'sourceURL' => $result->url,
            'creditsUsed' => $result->creditsUsed,
            'latencyMs' => $result->latencyMs,
            'waitFor' => (int) config('taste.curation.capture_wait_ms', 2500),
            'fold_png_path' => $foldPngPath,
            'fold_size' => [$fold['width'], $fold['height']],
            'full_size' => [$full['width'], $full['height']],
            'orig_full_height' => $full['orig_height'],
            'mobile_size' => $mobile !== null ? [$mobile['width'], $mobile['height']] : null,
            'orig_mobile_height' => $mobile['orig_height'] ?? null,
            'mobile_truncated' => $mobile['truncated'] ?? false,
            'links_count' => count($result->links),
            'links' => array_slice($result->links, 0, 50),
        ];
        $capture->save();

        // A successful capture clears any previous permanent-failure marker.
        $updates = ['current_capture_id' => $capture->id, 'capture_failed_at' => null];

        if ($design->site_name === null || trim($design->site_name) === '') {
            $updates['site_name'] = $this->deriveSiteName($design->url, $result->branding, $result->metadata);
        }

        if ($design->status === DesignStatus::Pending) {
            $updates['status'] = DesignStatus::Processing;
        }

        $design->forceFill($updates)->save();
        $design->setRelation('currentCapture', $capture);

        return $capture;
    }

    public function hasFreshCapture(Design $design): bool
    {
        $capture = $design->currentCapture;
        if (! $capture instanceof DesignCapture || $capture->captured_at === null) {
            return false;
        }

        $recaptureMonths = max(1, (int) config('taste.curation.recapture_months', 12));

        return $capture->captured_at->gt(now()->subMonths($recaptureMonths));
    }

    /**
     * Resolve a non-WebP local file path for the fold image (needed by Decisions / Vision APIs).
     */
    public static function resolveFoldPngPath(DesignCapture $capture): ?string
    {
        $diskName = (string) config('taste.storage.disk', 'taste');
        $disk = Storage::disk($diskName);

        $metaPng = $capture->firecrawl_meta['fold_png_path'] ?? null;
        if (is_string($metaPng) && $metaPng !== '' && $disk->exists($metaPng)) {
            return $disk->path($metaPng);
        }

        if ($capture->fold_path !== null) {
            $sibling = preg_replace('/\.webp$/i', '.png', $capture->fold_path);
            if (is_string($sibling) && $disk->exists($sibling)) {
                return $disk->path($sibling);
            }

            if ($disk->exists($capture->fold_path)) {
                return $disk->path($capture->fold_path);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $branding
     * @param  array<string, mixed>  $metadata
     */
    private function deriveSiteName(string $url, ?array $branding, array $metadata): string
    {
        $brandName = $branding['brandName'] ?? null;
        if (is_string($brandName) && trim($brandName) !== '') {
            return Str::limit(trim($brandName), 150, '');
        }

        $title = $metadata['title'] ?? null;
        if (is_string($title) && trim($title) !== '') {
            return Str::limit(trim($title), 150, '');
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? preg_replace('/^www\./i', '', $host) ?? $host : $url;
    }
}
