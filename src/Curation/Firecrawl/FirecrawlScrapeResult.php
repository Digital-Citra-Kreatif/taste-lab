<?php

declare(strict_types=1);

namespace TasteLab\Curation\Firecrawl;

/**
 * Normalized response payload from a Firecrawl v2 /scrape request.
 */
final readonly class FirecrawlScrapeResult
{
    /**
     * @param  list<string>  $links
     * @param  array<string, mixed>|null  $branding
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $url,
        public string $rawHtml,
        public ?string $foldScreenshotSource,
        public ?string $fullScreenshotSource,
        public ?string $mobileScreenshotSource,
        public ?array $branding,
        public array $links,
        public array $metadata,
        public int $creditsUsed = 1,
        public int $latencyMs = 0,
    ) {}
}
