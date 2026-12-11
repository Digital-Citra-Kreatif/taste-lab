<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use App\Enums\Taste\CrawlRunStatus;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\CrawlRun;
use App\Models\Taste\Design;
use App\Models\Taste\Source;
use DOMDocument;
use Illuminate\Support\Collection;
use TasteLab\Curation\Exceptions\CurationException;
use TasteLab\Curation\Firecrawl\FirecrawlClient;
use Throwable;

/**
 * Discovers candidate website URLs from gallery, own, manual, and search sources (SPEC §6.2).
 */
final class DiscoveryService
{
    /** @var list<string> */
    private const array DEFAULT_EXCLUDED_HOSTS = [
        'twitter.com',
        'x.com',
        'instagram.com',
        'facebook.com',
        'fb.com',
        'linkedin.com',
        'youtube.com',
        'youtu.be',
        'tiktok.com',
        'pinterest.com',
        'dribbble.com',
        'behance.net',
        'github.com',
        'gitlab.com',
        'discord.com',
        'discord.gg',
        't.me',
        'medium.com',
        'reddit.com',
        'substack.com',
        'vimeo.com',
        'spotify.com',
        'apple.com',
        'apps.apple.com',
        'play.google.com',
        'fonts.google.com',
        'cdnjs.cloudflare.com',
        'cloudflare.com',
        'w3.org',
        'schema.org',
        'gravatar.com',
        'webflow.com',
        'webflow.grsm.io',
        'grsm.io',
        'framer.com',
        'framer.university',
        'framer.supply',
        'squarespace.com',
        'wix.com',
        'wordpress.org',
        'shopify.com',
        'readymag.com',
        'mobbin.com',
        'recent.design',
        'relume.io',
        'typewolf.com',
        'spline.design',
        'rive.app',
        'buymeacoffee.com',
        'patreon.com',
        'notion.so',
        'notion.site',
        'linktr.ee',
        'bit.ly',
        'awwwards.com',
        'godly.website',
        'land-book.com',
        'siteinspire.com',
        'lapa.ninja',
        'onepagelove.com',
        'minimal.gallery',
        'httpster.net',
        'hoverstat.es',
        'imajiner.id',
    ];

    /** @var list<string> */
    private const array TRACKING_QUERY_PARAMS = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'ref',
        'via',
        'fbclid',
        'gclid',
        'mc_cid',
        'mc_eid',
    ];

    public function __construct(
        private readonly FirecrawlClient $firecrawl,
    ) {}

    /**
     * Run discovery for a source and persist newly found pending designs.
     *
     * @return array{crawl_run: CrawlRun, designs: Collection<int, Design>}
     */
    public function discover(Source $source, ?int $limit = null, ?CrawlRun $existingRun = null): array
    {
        if ($existingRun instanceof CrawlRun) {
            $existingRun->forceFill([
                'status' => CrawlRunStatus::Running,
                'started_at' => $existingRun->started_at ?? now(),
                'stats' => $existingRun->stats ?? [],
            ])->save();
            $crawlRun = $existingRun;
        } else {
            $crawlRun = CrawlRun::query()->create([
                'source_id' => $source->id,
                'status' => CrawlRunStatus::Running,
                'started_at' => now(),
                'stats' => [],
            ]);
        }

        try {
            $candidates = match ($source->kind) {
                SourceKind::Gallery => $this->discoverGallery($source, $limit),
                SourceKind::Own => $this->discoverOwn($source, $limit),
                SourceKind::Manual => $this->discoverManual($source, $limit),
                SourceKind::Search => $this->discoverSearch($source, $limit),
            };

            $created = new Collection;
            $skippedExisting = 0;
            $seenInRun = [];

            foreach ($candidates as $candidate) {
                if ($limit !== null && $created->count() >= $limit) {
                    break;
                }

                $normalized = self::normalizeCandidateUrl($candidate['url']);
                if ($normalized === null) {
                    continue;
                }

                if (isset($seenInRun[$normalized])) {
                    continue;
                }
                $seenInRun[$normalized] = true;

                if (Design::withTrashed()->where('url', $normalized)->exists()) {
                    $skippedExisting++;

                    continue;
                }

                $design = Design::query()->create([
                    'url' => $normalized,
                    'site_name' => $candidate['site_name'] ?? null,
                    'source_id' => $source->id,
                    'source_kind' => $source->kind,
                    'status' => DesignStatus::Pending,
                ]);

                $created->push($design);
            }

            $crawlRun->update([
                'status' => CrawlRunStatus::Completed,
                'finished_at' => now(),
                'stats' => [
                    'candidates_seen' => count($candidates),
                    'discovered' => $created->count(),
                    'skipped_existing' => $skippedExisting,
                    'design_ids' => $created->pluck('id')->all(),
                ],
            ]);

            $source->forceFill(['last_crawled_at' => now()])->save();

            return [
                'crawl_run' => $crawlRun->fresh() ?? $crawlRun,
                'designs' => $created,
            ];
        } catch (Throwable $e) {
            $crawlRun->update([
                'status' => CrawlRunStatus::Failed,
                'finished_at' => now(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public static function normalizeCandidateUrl(string $rawUrl): ?string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || ! str_starts_with($trimmed, 'http://') && ! str_starts_with($trimmed, 'https://')) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts) || ! isset($parts['host']) || $parts['host'] === '') {
            return null;
        }

        if (isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $queryParams);
            foreach (self::TRACKING_QUERY_PARAMS as $param) {
                unset($queryParams[$param]);
            }
            $query = http_build_query($queryParams);
            $rebuilt = ($parts['scheme'] ?? 'https').'://'.$parts['host']
                .(isset($parts['port']) ? ':'.$parts['port'] : '')
                .($parts['path'] ?? '')
                .($query !== '' ? '?'.$query : '');

            return Design::normalizeUrl($rebuilt);
        }

        return Design::normalizeUrl($trimmed);
    }

    /**
     * @return list<array{url: string, site_name: ?string}>
     */
    private function discoverGallery(Source $source, ?int $limit): array
    {
        $config = $source->config ?? [];
        $galleryUrl = is_string($config['url'] ?? null) ? $config['url'] : '';
        if ($galleryUrl === '') {
            throw new CurationException("Gallery source [{$source->name}] is missing config.url.");
        }

        $galleryHost = strtolower((string) parse_url($galleryUrl, PHP_URL_HOST));
        $galleryRootHost = preg_replace('/^www\./i', '', $galleryHost) ?? $galleryHost;
        $mode = (string) ($config['discovery_mode'] ?? 'scrape_then_details');
        $detailPattern = is_string($config['detail_url_pattern'] ?? null) ? $config['detail_url_pattern'] : null;
        $maxDetailPages = max(1, (int) ($config['max_detail_pages'] ?? ($limit !== null ? min(30, $limit * 2) : 20)));
        $extraExcluded = is_array($config['outbound_exclude_hosts'] ?? null)
            ? array_values(array_filter(array_map('strval', $config['outbound_exclude_hosts'])))
            : [];
        $excludedHosts = array_values(array_unique([...self::DEFAULT_EXCLUDED_HOSTS, $galleryRootHost, ...$extraExcluded]));

        $indexLinks = [];
        if (in_array($mode, ['map_then_details', 'map_outbound'], true)) {
            $indexLinks = $this->firecrawl->map($galleryUrl, ['limit' => 250], related: $source);
        } else {
            $scraped = $this->firecrawl->scrape($galleryUrl, ['links', 'rawHtml'], [
                'waitFor' => (int) ($config['wait_ms'] ?? 2000),
            ], related: $source);
            $indexLinks = $this->extractLinksFromScrapePayload($scraped);
        }

        $candidates = [];
        $detailMatched = [];

        if ($detailPattern !== null && $detailPattern !== '' && in_array($mode, ['scrape_then_details', 'map_then_details'], true)) {
            $detailUrls = [];
            foreach ($indexLinks as $link) {
                if (@preg_match($detailPattern, $link) === 1) {
                    $detailUrls[$link] = true;
                }
            }

            $detailSlice = array_slice(array_keys($detailUrls), 0, $maxDetailPages);
            foreach ($detailSlice as $detailUrl) {
                if ($limit !== null && count($detailMatched) >= $limit * 2) {
                    break;
                }

                try {
                    $detailPayload = $this->firecrawl->scrape($detailUrl, ['links', 'rawHtml'], [
                        'waitFor' => (int) ($config['wait_ms'] ?? 1500),
                    ], related: $source);

                    $detailLinks = $this->extractLinksFromScrapePayload($detailPayload);
                    foreach ($this->filterOutboundLinks($detailLinks, $excludedHosts) as $found) {
                        $detailMatched[] = $found;
                    }
                } catch (Throwable) {
                    // Continue past individual broken gallery detail pages
                }
            }

            $candidates = $detailMatched;
        }

        if ($candidates === [] && ! in_array($mode, ['details_only'], true)) {
            $candidates = $this->filterOutboundLinks($indexLinks, $excludedHosts);
        }

        return $this->dedupeCandidateList($candidates);
    }

    /**
     * @return list<array{url: string, site_name: ?string}>
     */
    private function discoverOwn(Source $source, ?int $limit): array
    {
        $config = $source->config ?? [];

        if (is_array($config['urls'] ?? null) && $config['urls'] !== []) {
            return $this->normalizeConfigUrls($config['urls']);
        }

        $seedFile = is_string($config['seed_file'] ?? null) ? $config['seed_file'] : null;
        if ($seedFile !== null && is_file($seedFile) && is_readable($seedFile)) {
            $parsed = $this->parseMarkdownSeedFile($seedFile);
            if ($parsed !== []) {
                return $limit !== null ? array_slice($parsed, 0, $limit) : $parsed;
            }
        }

        $url = is_string($config['url'] ?? null) ? $config['url'] : '';
        if ($url !== '') {
            $scraped = $this->firecrawl->scrape($url, ['links', 'rawHtml'], [
                'waitFor' => (int) ($config['wait_ms'] ?? 2000),
            ], related: $source);

            $links = $this->extractLinksFromScrapePayload($scraped);

            return $this->filterOutboundLinks($links, self::DEFAULT_EXCLUDED_HOSTS);
        }

        return [];
    }

    /**
     * @return list<array{url: string, site_name: ?string}>
     */
    private function discoverManual(Source $source, ?int $limit): array
    {
        $config = $source->config ?? [];
        $urls = is_array($config['urls'] ?? null) ? $config['urls'] : [];
        $candidates = $this->normalizeConfigUrls($urls);

        return $limit !== null ? array_slice($candidates, 0, $limit) : $candidates;
    }

    /**
     * @return list<array{url: string, site_name: ?string}>
     */
    private function discoverSearch(Source $source, ?int $limit): array
    {
        $config = $source->config ?? [];
        $query = is_string($config['query'] ?? null) ? trim($config['query']) : '';
        if ($query === '') {
            throw new CurationException("Search source [{$source->name}] is missing config.query.");
        }

        $searchLimit = $limit !== null ? min(50, max(1, $limit * 2)) : (int) ($config['limit'] ?? 20);
        $results = $this->firecrawl->search($query, ['limit' => $searchLimit], related: $source);

        $candidates = [];
        foreach ($results as $row) {
            if ($this->isExcludedUrl($row['url'], self::DEFAULT_EXCLUDED_HOSTS)) {
                continue;
            }

            $candidates[] = [
                'url' => $row['url'],
                'site_name' => $row['title'],
            ];
        }

        return $this->dedupeCandidateList($candidates);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function extractLinksFromScrapePayload(array $payload): array
    {
        $links = [];
        if (is_array($payload['links'] ?? null)) {
            foreach ($payload['links'] as $link) {
                if (is_string($link) && $link !== '') {
                    $links[] = $link;
                }
            }
        }

        $rawHtml = is_string($payload['rawHtml'] ?? null) ? $payload['rawHtml'] : '';
        if ($rawHtml !== '') {
            $dom = new DOMDocument;
            @$dom->loadHTML($rawHtml);
            foreach ($dom->getElementsByTagName('a') as $anchor) {
                $href = trim($anchor->getAttribute('href'));
                if ($href !== '' && (str_starts_with($href, 'http://') || str_starts_with($href, 'https://'))) {
                    $links[] = $href;
                }
            }
        }

        return array_values(array_unique($links));
    }

    /**
     * @param  list<string>  $links
     * @param  list<string>  $excludedHosts
     * @return list<array{url: string, site_name: ?string}>
     */
    private function filterOutboundLinks(array $links, array $excludedHosts): array
    {
        $results = [];

        foreach ($links as $link) {
            if ($this->isExcludedUrl($link, $excludedHosts)) {
                continue;
            }

            // Skip direct asset/file links (images, pdfs, css, js)
            $path = strtolower((string) parse_url($link, PHP_URL_PATH));
            if (preg_match('/\.(png|jpe?g|webp|gif|svg|pdf|css|js|xml|json|zip|mp4|woff2?)$/', $path) === 1) {
                continue;
            }

            $results[] = [
                'url' => $link,
                'site_name' => null,
            ];
        }

        return $results;
    }

    /**
     * @param  list<string>  $excludedHosts
     */
    private function isExcludedUrl(string $url, array $excludedHosts): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return true;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return true;
        }

        $host = strtolower($parts['host']);
        $host = preg_replace('/^www\./i', '', $host) ?? $host;

        foreach ($excludedHosts as $excluded) {
            $ex = strtolower(trim($excluded));
            if ($ex === '') {
                continue;
            }

            if ($host === $ex || str_ends_with($host, '.'.$ex)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $urls
     * @return list<array{url: string, site_name: ?string}>
     */
    private function normalizeConfigUrls(array $urls): array
    {
        $candidates = [];

        foreach ($urls as $item) {
            if (is_string($item) && trim($item) !== '') {
                $candidates[] = ['url' => trim($item), 'site_name' => null];
            } elseif (is_array($item) && is_string($item['url'] ?? null) && trim($item['url']) !== '') {
                $candidates[] = [
                    'url' => trim($item['url']),
                    'site_name' => is_string($item['site_name'] ?? null) ? $item['site_name'] : (is_string($item['name'] ?? null) ? $item['name'] : null),
                ];
            }
        }

        return $this->dedupeCandidateList($candidates);
    }

    /**
     * Parse lines like `- Name | category | https://example.com | 200` from portfolio-sources.md.
     *
     * @return list<array{url: string, site_name: ?string}>
     */
    private function parseMarkdownSeedFile(string $path): array
    {
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (! is_array($lines)) {
            return [];
        }

        $candidates = [];
        foreach ($lines as $line) {
            if (! str_starts_with(trim($line), '- ')) {
                continue;
            }

            $parts = array_map('trim', explode('|', substr(trim($line), 2)));
            if (count($parts) < 3) {
                continue;
            }

            $name = $parts[0];
            $url = $parts[2];
            $status = $parts[3] ?? '200';

            if ($status === '000' || ! str_starts_with($url, 'http')) {
                continue;
            }

            $candidates[] = [
                'url' => $url,
                'site_name' => $name !== '' ? $name : null,
            ];
        }

        return $this->dedupeCandidateList($candidates);
    }

    /**
     * @param  list<array{url: string, site_name: ?string}>  $candidates
     * @return list<array{url: string, site_name: ?string}>
     */
    private function dedupeCandidateList(array $candidates): array
    {
        $unique = [];
        foreach ($candidates as $candidate) {
            $normalized = self::normalizeCandidateUrl($candidate['url']);
            if ($normalized === null || isset($unique[$normalized])) {
                continue;
            }

            $unique[$normalized] = [
                'url' => $normalized,
                'site_name' => $candidate['site_name'],
            ];
        }

        return array_values($unique);
    }
}
