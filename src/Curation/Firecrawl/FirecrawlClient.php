<?php

declare(strict_types=1);

namespace TasteLab\Curation\Firecrawl;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Exceptions\FirecrawlException;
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

    /**
     * Download an image from a Firecrawl screenshot URL or decode a data URL.
     *
     * @throws FirecrawlException
     */
    public function downloadBinary(string $source): string
    {
        if (str_starts_with($source, 'data:')) {
            if (preg_match('/^data:[^;]+;base64,(.+)$/s', $source, $matches) !== 1) {
                throw new FirecrawlException('Malformed base64 screenshot data URL.');
            }

            $decoded = base64_decode(preg_replace('/\s+/', '', $matches[1]) ?? '', true);
            if ($decoded === false || $decoded === '') {
                throw new FirecrawlException('Failed to decode base64 screenshot data.');
            }

            return $decoded;
        }

        $timeout = (int) config('taste.firecrawl.timeout_seconds', 120);

        try {
            /** @var Response $response */
            $response = Http::timeout($timeout)->retry(2, 500)->get($source);
            $response->throw();
            $body = $response->body();

            if ($body === '') {
                throw new FirecrawlException("Downloaded empty screenshot body from [{$source}].");
            }

            return $body;
        } catch (Throwable $e) {
            if ($e instanceof FirecrawlException) {
                throw $e;
            }

            $status = $e instanceof RequestException ? $e->response->status() : null;

            throw new FirecrawlException(
                "Failed to download Firecrawl asset [{$source}]: {$e->getMessage()}",
                $status,
                $e,
            );
        }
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

        $apiKey = (string) config('taste.firecrawl.key', '');
        $baseUrl = rtrim((string) config('taste.firecrawl.url', 'https://api.firecrawl.dev/v2'), '/');
        $timeout = (int) config('taste.firecrawl.timeout_seconds', 120);
        $maxRetries = max(0, (int) config('taste.firecrawl.retries', 2));
        $retryDelayMs = max(100, (int) config('taste.firecrawl.retry_delay_ms', 1500));
        $creditUsdEstimate = (float) config('taste.firecrawl.credit_usd_estimate', 0.0);

        if (trim($apiKey) === '') {
            throw new FirecrawlException('FIRECRAWL_API_KEY is not configured.');
        }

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
                    $message = is_array($json) && is_string($json['error'] ?? null)
                        ? $json['error']
                        : "Firecrawl /{$endpoint} failed with HTTP {$status}.";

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
                        promptBody: $targetLabel,
                        meta: ['endpoint' => $endpoint, 'target' => $targetLabel],
                    );

                    if (! $this->isRetryableStatus($status) || $attempt > $maxRetries) {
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
                    promptBody: $targetLabel,
                    meta: [
                        'endpoint' => $endpoint,
                        'target' => $targetLabel,
                        'credits_used' => $creditsUsed,
                    ],
                );

                $json['_latency_ms'] = $latencyMs;

                return $json;
            } catch (ConnectionException $e) {
                $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
                $exception = new FirecrawlException(
                    "Firecrawl /{$endpoint} connection error: {$e->getMessage()}",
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
                    errorMessage: $e->getMessage(),
                    latencyMs: $latencyMs,
                    related: $related,
                    scope: AiCall::SCOPE_CURATION,
                    promptBody: $targetLabel,
                    meta: ['endpoint' => $endpoint, 'target' => $targetLabel],
                );

                if ($attempt > $maxRetries) {
                    throw $exception;
                }

                Sleep::for(min(30_000, $retryDelayMs * $attempt))->milliseconds();
            }
        }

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
