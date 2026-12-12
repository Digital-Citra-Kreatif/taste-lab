<?php

declare(strict_types=1);

namespace TasteLab\Curation\Firecrawl;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Exceptions\FirecrawlException;
use TasteLab\Curation\Exceptions\InsufficientFirecrawlCreditsException;
use Throwable;

/**
 * Client for Firecrawl v2 API (/scrape, /map, /search) with retries,
 * timeouts, cookie-banner dismissal actions, and taste_ai_calls logging.
 */
final class FirecrawlClient
{
    private const string COOKIE_DISMISS_JS = <<<'JS'
(() => {
    const selectors = [
        '#onetrust-accept-btn-handler',
        '#CybotCookiebotDialogBodyLevelButtonLevelOptinAllowAll',
        '#CybotCookiebotDialogBodyButtonAccept',
        '[data-testid="cookie-policy-dialog-accept-button"]',
        '[data-cookiefirst-action="accept"]',
        '.cc-btn.cc-allow',
        '.cc-accept',
        'button[aria-label*="accept cookies" i]',
        'button[aria-label*="accept all" i]',
        'button[id*="accept-cookie" i]',
        'button[class*="accept-cookie" i]'
    ];
    for (const selector of selectors) {
        try {
            const el = document.querySelector(selector);
            if (el && typeof el.click === 'function') {
                el.click();
                break;
            }
        } catch {}
    }
})();
JS;

    public function __construct(
        private readonly AiCallLogger $logger,
        private readonly BudgetGuard $budgets,
    ) {}

    /**
     * Remaining Firecrawl credits from GET /team/credit-usage, cached for
     * `taste.firecrawl.credit_check_ttl_seconds`. Returns null when usage
     * cannot be determined (no key, request failure, malformed payload) so
     * offline/fake environments are never blocked by the credit floor.
     */
    public function remainingCredits(): ?int
    {
        $cached = Cache::get('firecrawl:remaining_credits');
        if (is_int($cached)) {
            return $cached;
        }

        $apiKey = (string) config('taste.firecrawl.key', '');
        if (trim($apiKey) === '') {
            return null;
        }

        $baseUrl = rtrim((string) config('taste.firecrawl.url', 'https://api.firecrawl.dev/v2'), '/');

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken($apiKey)
                ->acceptJson()
                ->timeout(10)
                ->get('team/credit-usage');
        } catch (Throwable) {
            return null;
        }

        if ($response->failed()) {
            return null;
        }

        $remaining = $response->json('data.remainingCredits');
        if (! is_numeric($remaining)) {
            return null;
        }

        $remaining = (int) $remaining;
        $ttl = max(0, (int) config('taste.firecrawl.credit_check_ttl_seconds', 180));
        if ($ttl > 0) {
            Cache::put('firecrawl:remaining_credits', $remaining, $ttl);
        }

        return $remaining;
    }

    /**
     * @throws InsufficientFirecrawlCreditsException When remaining credits are
     *                                               below the configured floor.
     */
    public function assertCreditsAboveFloor(): void
    {
        $floor = (int) config('taste.firecrawl.credit_floor', 400);
        if ($floor <= 0) {
            return;
        }

        $remaining = $this->remainingCredits();
        if ($remaining === null || $remaining >= $floor) {
            return;
        }

        throw new InsufficientFirecrawlCreditsException(
            "Firecrawl credit floor reached: {$remaining} remaining credits is below the configured floor of {$floor}; capture stopped."
        );
    }

    /**
     * Scrape a target website for full capture (fold + full + mobile screenshots, rawHtml, branding, links).
     *
     * @param  array<string, mixed>  $options
     *
     * @throws FirecrawlException
     */
    public function scrapeForCapture(
        string $url,
        array $options = [],
        ?Model $related = null,
    ): FirecrawlScrapeResult {
        $waitMs = (int) ($options['waitFor'] ?? config('taste.curation.capture_wait_ms', 2500));

        $payload = [
            'url' => $url,
            'formats' => [
                'rawHtml',
                'branding',
                'links',
                [
                    'type' => 'screenshot',
                    'fullPage' => true,
                    'viewport' => ['width' => 1440, 'height' => 900],
                ],
            ],
            'waitFor' => $waitMs,
            'actions' => [
                ['type' => 'executeJavascript', 'script' => self::COOKIE_DISMISS_JS],
                ['type' => 'screenshot', 'fullPage' => false, 'viewport' => ['width' => 1440, 'height' => 900]],
                ['type' => 'screenshot', 'fullPage' => true, 'viewport' => ['width' => 390, 'height' => 844]],
            ],
        ];

        try {
            $response = $this->post('scrape', $payload, $url, $related);
        } catch (FirecrawlException $e) {
            // Some sites reject JS execution or viewport-switching actions with SCRAPE_ACTION_ERROR (500/422).
            // Fall back to a plain fold+full scrape without actions so capture still succeeds.
            if ($e->statusCode === 500 || $e->statusCode === 422) {
                $fallbackPayload = [
                    'url' => $url,
                    'formats' => [
                        'rawHtml',
                        'branding',
                        'links',
                        [
                            'type' => 'screenshot',
                            'fullPage' => true,
                            'viewport' => ['width' => 1440, 'height' => 900],
                        ],
                    ],
                    'waitFor' => $waitMs,
                    'actions' => [
                        ['type' => 'screenshot', 'fullPage' => false, 'viewport' => ['width' => 1440, 'height' => 900]],
                    ],
                ];

                $response = $this->post('scrape', $fallbackPayload, $url, $related);
            } else {
                throw $e;
            }
        }

        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $actions = is_array($data['actions'] ?? null) ? $data['actions'] : [];
        $actionShots = is_array($actions['screenshots'] ?? null) ? array_values($actions['screenshots']) : [];

        $foldSource = isset($actionShots[0]) && is_string($actionShots[0]) ? $actionShots[0] : null;
        $mobileSource = isset($actionShots[1]) && is_string($actionShots[1]) ? $actionShots[1] : null;
        $fullSource = is_string($data['screenshot'] ?? null) ? $data['screenshot'] : null;

        $links = [];
        if (is_array($data['links'] ?? null)) {
            foreach ($data['links'] as $link) {
                if (is_string($link) && $link !== '') {
                    $links[] = $link;
                }
            }
        }

        $creditsUsed = isset($metadata['creditsUsed']) && is_numeric($metadata['creditsUsed'])
            ? (int) $metadata['creditsUsed']
            : 1;

        return new FirecrawlScrapeResult(
            url: (string) ($metadata['sourceURL'] ?? $metadata['url'] ?? $url),
            rawHtml: (string) ($data['rawHtml'] ?? ''),
            foldScreenshotSource: $foldSource,
            fullScreenshotSource: $fullSource,
            mobileScreenshotSource: $mobileSource,
            branding: is_array($data['branding'] ?? null) ? $data['branding'] : null,
            links: $links,
            metadata: $metadata,
            creditsUsed: $creditsUsed,
            latencyMs: (int) ($response['_latency_ms'] ?? 0),
        );
    }

    /**
     * Scrape lightweight formats (links, rawHtml) without screenshots (for gallery discovery).
     *
     * @param  list<string|array<string, mixed>>  $formats
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     *
     * @throws FirecrawlException
     */
    public function scrape(
        string $url,
        array $formats = ['links', 'rawHtml'],
        array $options = [],
        ?Model $related = null,
    ): array {
        $payload = array_merge([
            'url' => $url,
            'formats' => $formats,
            'waitFor' => (int) ($options['waitFor'] ?? 1500),
        ], $options);

        $response = $this->post('scrape', $payload, $url, $related);

        return is_array($response['data'] ?? null) ? $response['data'] : [];
    }

    /**
     * Map a domain/gallery URL to discover candidate links.
     *
     * @param  array<string, mixed>  $options
     * @return list<string>
     *
     * @throws FirecrawlException
     */
    public function map(string $url, array $options = [], ?Model $related = null): array
    {
        $payload = array_merge([
            'url' => $url,
            'limit' => (int) ($options['limit'] ?? 200),
        ], $options);

        $response = $this->post('map', $payload, $url, $related);

        $rawLinks = $response['links'] ?? ($response['data'] ?? []);
        if (! is_array($rawLinks)) {
            return [];
        }

        $links = [];
        foreach ($rawLinks as $item) {
            if (is_string($item) && $item !== '') {
                $links[] = $item;
            } elseif (is_array($item) && is_string($item['url'] ?? null) && $item['url'] !== '') {
                $links[] = $item['url'];
            }
        }

        return array_values(array_unique($links));
    }

    /**
     * Run a Firecrawl web search for gap filling.
     *
     * @param  array<string, mixed>  $options
     * @return list<array{url: string, title: string|null, description: string|null}>
     *
     * @throws FirecrawlException
     */
    public function search(string $query, array $options = [], ?Model $related = null): array
    {
        $payload = array_merge([
            'query' => $query,
            'limit' => (int) ($options['limit'] ?? 20),
        ], $options);

        $response = $this->post('search', $payload, $query, $related);

        $rawData = $response['data'] ?? [];
        if (is_array($rawData) && isset($rawData['web']) && is_array($rawData['web'])) {
            $rawData = $rawData['web'];
        }

        if (! is_array($rawData)) {
            return [];
        }

        $results = [];
        foreach ($rawData as $item) {
            if (! is_array($item) || ! is_string($item['url'] ?? null) || $item['url'] === '') {
                continue;
            }

            $results[] = [
                'url' => $item['url'],
                'title' => is_string($item['title'] ?? null) ? $item['title'] : null,
                'description' => is_string($item['description'] ?? null) ? $item['description'] : null,
            ];
        }

        return $results;
    }

    /** @var list<string> */
    private const array ALLOWED_IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/webp'];

    /**
     * Download an image from a Firecrawl screenshot URL or decode a data URL.
     *
     * Hardened against oversized/hostile assets: only allowlisted HTTPS
     * origins (with bounded, re-validated redirects) are fetched, downloads
     * stream to a temp file with byte and decoded-pixel limits, and the
     * detected MIME type must be an allowed image type. Exception messages
     * never contain query strings (signed-URL secrets).
     *
     * @throws FirecrawlException
     */
    public function downloadBinary(string $source): string
    {
        if (str_starts_with($source, 'data:')) {
            return $this->decodeDataUrl($source);
        }

        $this->assertAllowedAssetUrl($source);

        $timeout = (int) config('taste.firecrawl.timeout_seconds', 120);
        $maxBytes = $this->maxBytes();
        $sink = tempnam(sys_get_temp_dir(), 'firecrawl-asset-');

        if ($sink === false) {
            throw new FirecrawlException('Could not allocate a temporary file for asset download.');
        }

        try {
            /** @var Response $response */
            $response = Http::timeout($timeout)
                ->retry(2, 500)
                ->withOptions([
                    'sink' => $sink,
                    'allow_redirects' => [
                        'max' => $this->maxRedirects(),
                        'strict' => true,
                        'referer' => false,
                        'protocols' => ['https'],
                        'on_redirect' => function ($request, $redirectResponse, $uri): void {
                            $this->assertAllowedAssetUrl((string) $uri);
                        },
                        'on_headers' => function ($redirectResponse) use ($maxBytes): void {
                            $length = $redirectResponse->getHeaderLine('Content-Length');

                            if ($length !== '' && is_numeric($length) && (int) $length > $maxBytes) {
                                throw new FirecrawlException('Firecrawl asset exceeds the maximum download size.');
                            }
                        },
                    ],
                ])
                ->get($source);

            if ($response->failed()) {
                throw new FirecrawlException(
                    sprintf('Failed to download Firecrawl asset [%s] with HTTP %d.', self::sanitizeUrlForErrors($source), $response->status()),
                    $response->status(),
                );
            }

            $size = @filesize($sink) ?: 0;
            $body = $size > 0 ? @file_get_contents($sink) : false;

            // Test fakes / handlers that ignore the sink keep the body on the response.
            if (($body === false || $body === '') && $response->body() !== '') {
                $body = $response->body();
                $size = strlen($body);
            }

            if ($body === false || $body === '') {
                throw new FirecrawlException(sprintf('Downloaded empty screenshot body from [%s].', self::sanitizeUrlForErrors($source)));
            }

            if ($size > $maxBytes) {
                throw new FirecrawlException('Firecrawl asset exceeds the maximum download size.');
            }

            $this->assertImageLimitsFromFile($sink, $body);

            return $body;
        } catch (Throwable $e) {
            if ($e instanceof FirecrawlException) {
                throw $e;
            }

            $status = $e instanceof RequestException ? $e->response->status() : null;

            throw new FirecrawlException(
                sprintf('Failed to download Firecrawl asset [%s]: %s', self::sanitizeUrlForErrors($source), self::sanitizeMessageUrls($e->getMessage())),
                $status,
                $e,
            );
        } finally {
            @unlink($sink);
        }
    }

    /**
     * @throws FirecrawlException
     */
    private function decodeDataUrl(string $source): string
    {
        if (preg_match('/^data:([^;,]+);base64,(.+)$/s', $source, $matches) !== 1) {
            throw new FirecrawlException('Malformed base64 screenshot data URL.');
        }

        $mime = strtolower(trim($matches[1]));

        if (! in_array($mime, self::ALLOWED_IMAGE_MIMES, true)) {
            throw new FirecrawlException(sprintf('Unsupported screenshot data URL MIME type [%s].', $mime));
        }

        $base64 = preg_replace('/\s+/', '', $matches[2]) ?? '';

        // Reject oversized payloads from the encoded length before decoding.
        $padding = strlen($base64) - strlen(rtrim($base64, '='));
        $estimatedBytes = intdiv(strlen($base64), 4) * 3 - $padding;

        if ($estimatedBytes > $this->maxBytes()) {
            throw new FirecrawlException('Firecrawl asset exceeds the maximum download size.');
        }

        $decoded = base64_decode($base64, true);

        if ($decoded === false || $decoded === '') {
            throw new FirecrawlException('Failed to decode base64 screenshot data.');
        }

        if (strlen($decoded) > $this->maxBytes()) {
            throw new FirecrawlException('Firecrawl asset exceeds the maximum download size.');
        }

        $this->assertImageLimitsFromString($decoded, $mime);

        return $decoded;
    }

    /**
     * @throws FirecrawlException
     */
    private function assertAllowedAssetUrl(string $url): void
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new FirecrawlException(sprintf('Refusing to download Firecrawl asset from invalid URL [%s].', self::sanitizeUrlForErrors($url)));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new FirecrawlException('Refusing to download Firecrawl asset from a URL with embedded credentials.');
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            throw new FirecrawlException(sprintf('Refusing to download Firecrawl asset over non-HTTPS origin [%s].', self::sanitizeUrlForErrors($url)));
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw new FirecrawlException(sprintf('Refusing to download Firecrawl asset from non-standard port [%s].', self::sanitizeUrlForErrors($url)));
        }

        $host = strtolower((string) $parts['host']);

        foreach ($this->allowedAssetHosts() as $pattern) {
            if ($pattern === $host || fnmatch($pattern, $host)) {
                return;
            }
        }

        throw new FirecrawlException(sprintf('Refusing to download Firecrawl asset from disallowed origin [%s].', self::sanitizeUrlForErrors($url)));
    }

    /**
     * Validate detected MIME type, dimensions and decoded-pixel count.
     * Uses header-only inspection (getimagesize) so hostile dimensions are
     * rejected without fully decoding the image into memory.
     *
     * @throws FirecrawlException
     */
    private function assertImageLimitsFromString(string $bytes, string $declaredMime): void
    {
        // Verify the actual bytes match an allowed image type, not just the claim.
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detected = $finfo !== false ? finfo_buffer($finfo, $bytes) : false;

        if ($finfo !== false) {
            finfo_close($finfo);
        }

        if (! is_string($detected) || ! in_array($detected, self::ALLOWED_IMAGE_MIMES, true)) {
            throw new FirecrawlException(sprintf('Downloaded asset is not an allowed image type [%s].', is_string($detected) ? $detected : 'unknown'));
        }

        $size = @getimagesizefromstring($bytes);

        if ($size === false) {
            throw new FirecrawlException('Downloaded asset is not a readable image.');
        }

        $this->assertPixelLimit((int) $size[0], (int) $size[1]);
    }

    /**
     * File-based variant used for streamed downloads (falls back to the
     * in-memory copy only when the sink file is unavailable, e.g. fakes).
     *
     * @throws FirecrawlException
     */
    private function assertImageLimitsFromFile(string $path, string $fallbackBytes): void
    {
        $size = @getimagesize($path);

        if ($size === false) {
            $this->assertImageLimitsFromString($fallbackBytes, 'image/png');

            return;
        }

        $mime = strtolower((string) $size['mime']);

        if (! in_array($mime, self::ALLOWED_IMAGE_MIMES, true)) {
            throw new FirecrawlException(sprintf('Downloaded asset is not an allowed image type [%s].', $mime !== '' ? $mime : 'unknown'));
        }

        $this->assertPixelLimit((int) $size[0], (int) $size[1]);
    }

    /**
     * @throws FirecrawlException
     */
    private function assertPixelLimit(int $width, int $height): void
    {
        $pixels = (float) $width * (float) $height;

        if ($pixels > (float) $this->maxPixels()) {
            throw new FirecrawlException(sprintf('Downloaded image dimensions %dx%d exceed the decoded-pixel limit.', $width, $height));
        }
    }

    /** @return list<string> */
    private function allowedAssetHosts(): array
    {
        $hosts = config('taste.firecrawl.allowed_asset_hosts');

        if (is_array($hosts) && $hosts !== []) {
            return array_values(array_map(static fn (mixed $host): string => strtolower(trim((string) $host)), $hosts));
        }

        return ['firecrawl.dev', '*.firecrawl.dev', '*.firecrawl.test'];
    }

    private function maxBytes(): int
    {
        return max(1, (int) config('taste.firecrawl.max_bytes', 25 * 1024 * 1024));
    }

    private function maxPixels(): int
    {
        return max(1, (int) config('taste.firecrawl.max_pixels', 60_000_000));
    }

    private function maxRedirects(): int
    {
        return max(0, (int) config('taste.firecrawl.max_redirects', 3));
    }

    /**
     * Strip query string, fragment and userinfo from a URL for safe use in
     * exception messages and logs (signed URLs carry secrets in the query).
     */
    public static function sanitizeUrlForErrors(string $url): string
    {
        if (str_starts_with($url, 'data:')) {
            $mime = preg_match('/^data:([^;,]+)/', $url, $m) === 1 ? $m[1] : 'unknown';

            return 'data:'.$mime;
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return '[invalid-url]';
        }

        $safe = strtolower((string) ($parts['scheme'] ?? 'https')).'://'.strtolower((string) $parts['host']);

        if (isset($parts['port'])) {
            $safe .= ':'.(int) $parts['port'];
        }

        $safe .= (string) ($parts['path'] ?? '');

        return $safe;
    }

    /**
     * Remove query strings from any URLs embedded in free-text messages.
     */
    public static function sanitizeMessageUrls(string $message): string
    {
        $result = preg_replace_callback(
            '/https?:\/\/[^\s"\'<>\)]+/i',
            static fn (array $m): string => self::sanitizeUrlForErrors($m[0]),
            $message,
        );

        return $result ?? $message;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws FirecrawlException
     */
    private function post(string $endpoint, array $payload, string $targetLabel, ?Model $related): array
    {
        $this->budgets->assertWithinBudget(AiCall::SCOPE_CURATION);

        // Logs/exceptions must never carry signed-URL query strings.
        $safeTarget = self::sanitizeMessageUrls($targetLabel);

        $apiKey = (string) config('taste.firecrawl.key', '');
        $baseUrl = rtrim((string) config('taste.firecrawl.url', 'https://api.firecrawl.dev/v2'), '/');
        $timeout = (int) config('taste.firecrawl.timeout_seconds', 120);
        $maxRetries = max(0, (int) config('taste.firecrawl.retries', 2));
        $retryDelayMs = max(100, (int) config('taste.firecrawl.retry_delay_ms', 1500));
        $creditUsdEstimate = (float) config('taste.firecrawl.credit_usd_estimate', 0.0);

        if (trim($apiKey) === '') {
            throw new FirecrawlException('FIRECRAWL_API_KEY is not configured.');
        }

        $reservationId = $this->budgets->reserve(
            AiCall::SCOPE_CURATION,
            null,
            $creditUsdEstimate > 0.0 ? max($creditUsdEstimate, (float) config('taste.budgets.estimate_usd', 0.25)) : null,
        );

        $attempt = 0;

        while ($attempt <= $maxRetries) {
            $attempt++;
            $startedAt = hrtime(true);

            try {
                /** @var Response $response */
                $response = Http::baseUrl($baseUrl)
                    ->withToken($apiKey)
                    ->acceptJson()
                    ->asJson()
                    ->timeout($timeout)
                    ->post($endpoint, $payload);

                $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
                $status = $response->status();
                $json = $response->json();

                if ($status >= 400 || ! is_array($json) || ($json['success'] ?? true) === false) {
                    $message = self::sanitizeMessageUrls(is_array($json) && is_string($json['error'] ?? null)
                        ? $json['error']
                        : "Firecrawl /{$endpoint} failed with HTTP {$status}.");

                    $exception = new FirecrawlException($message, $status);

                    $this->logger->record(
                        task: 'firecrawl',
                        tier: 'firecrawl',
                        provider: 'firecrawl',
                        model: "firecrawl-v2/{$endpoint}",
                        attempt: $attempt,
                        success: false,
                        statusCode: $status,
                        errorClass: FirecrawlException::class,
                        errorMessage: $message,
                        latencyMs: $latencyMs,
                        related: $related,
                        scope: AiCall::SCOPE_CURATION,
                        promptBody: $safeTarget,
                        meta: ['endpoint' => $endpoint, 'target' => $safeTarget],
                    );

                    if (! $this->isRetryableStatus($status) || $attempt > $maxRetries) {
                        $this->budgets->releaseReservation($reservationId);
                        throw $exception;
                    }

                    $retryAfter = $response->header('Retry-After');
                    $delayMs = is_numeric($retryAfter)
                        ? min(30_000, max(500, ((int) $retryAfter) * 1000))
                        : min(30_000, $retryDelayMs * $attempt);
                    Sleep::for($delayMs)->milliseconds();

                    continue;
                }

                $creditsUsed = $this->extractCreditsUsed($json, $endpoint);
                $costUsd = $this->resolveCostUsd($json, $creditsUsed, $creditUsdEstimate);

                $this->logger->record(
                    task: 'firecrawl',
                    tier: 'firecrawl',
                    provider: 'firecrawl',
                    model: "firecrawl-v2/{$endpoint}",
                    attempt: $attempt,
                    success: true,
                    statusCode: $status,
                    costUsd: $costUsd,
                    latencyMs: $latencyMs,
                    related: $related,
                    scope: AiCall::SCOPE_CURATION,
                    promptBody: $safeTarget,
                    meta: [
                        'endpoint' => $endpoint,
                        'target' => $safeTarget,
                        'credits_used' => $creditsUsed,
                    ],
                );

                $json['_latency_ms'] = $latencyMs;

                $this->budgets->settle($reservationId, $costUsd);

                return $json;
            } catch (ConnectionException $e) {
                $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
                $safeMessage = self::sanitizeMessageUrls($e->getMessage());
                $exception = new FirecrawlException(
                    "Firecrawl /{$endpoint} connection error: {$safeMessage}",
                    null,
                    $e,
                );

                $this->logger->record(
                    task: 'firecrawl',
                    tier: 'firecrawl',
                    provider: 'firecrawl',
                    model: "firecrawl-v2/{$endpoint}",
                    attempt: $attempt,
                    success: false,
                    errorClass: $e::class,
                    errorMessage: $safeMessage,
                    latencyMs: $latencyMs,
                    related: $related,
                    scope: AiCall::SCOPE_CURATION,
                    promptBody: $safeTarget,
                    meta: ['endpoint' => $endpoint, 'target' => $safeTarget],
                );

                if ($attempt > $maxRetries) {
                    $this->budgets->releaseReservation($reservationId);
                    throw $exception;
                }

                Sleep::for(min(30_000, $retryDelayMs * $attempt))->milliseconds();
            }
        }

        $this->budgets->releaseReservation($reservationId);

        throw new FirecrawlException("Firecrawl /{$endpoint} failed unexpectedly.");
    }

    private function isRetryableStatus(int $status): bool
    {
        return $status === 408 || $status === 429 || $status >= 500;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function extractCreditsUsed(array $json, string $endpoint): int
    {
        $credits = $json['creditsUsed']
            ?? $json['data']['metadata']['creditsUsed']
            ?? ($endpoint === 'scrape' ? 1 : 1);

        return is_numeric($credits) ? max(0, (int) $credits) : 1;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function resolveCostUsd(array $json, int $creditsUsed, float $creditUsdEstimate): ?float
    {
        if (isset($json['usage']['cost']) && is_numeric($json['usage']['cost'])) {
            return (float) $json['usage']['cost'];
        }

        if ($creditUsdEstimate > 0.0 && $creditsUsed > 0) {
            return round($creditsUsed * $creditUsdEstimate, 8);
        }

        return null;
    }
}
