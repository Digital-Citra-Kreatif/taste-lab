<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use TasteLab\Curation\Exceptions\FirecrawlException;
use TasteLab\Curation\Firecrawl\FirecrawlClient;

beforeEach(function (): void {
    Sleep::fake();
    config([
        'taste.firecrawl.key' => 'fc-test-key',
        'taste.firecrawl.url' => 'https://api.firecrawl.test/v2',
        'taste.firecrawl.allowed_asset_hosts' => ['*.firecrawl.test', 'firecrawl.test'],
        'taste.firecrawl.max_bytes' => 1_000_000,
        'taste.firecrawl.max_pixels' => 60_000_000,
        'taste.firecrawl.max_redirects' => 3,
    ]);
});

function hardeningPng(int $width, int $height): string
{
    $img = imagecreatetruecolor($width, $height);
    $bg = imagecolorallocate($img, 240, 240, 240);
    imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $bg === false ? 0 : $bg);
    ob_start();
    imagepng($img);
    $bytes = (string) ob_get_clean();
    imagedestroy($img);

    return $bytes;
}

it('rejects asset downloads from disallowed or non-HTTPS origins before sending', function (): void {
    Http::fake();

    $client = app(FirecrawlClient::class);

    expect(fn () => $client->downloadBinary('https://evil.example.com/steal.png?sig=abc123'))
        ->toThrow(FirecrawlException::class, 'disallowed origin')
        ->and(fn () => $client->downloadBinary('http://cdn.firecrawl.test/shot.png'))
        ->toThrow(FirecrawlException::class, 'non-HTTPS');

    Http::assertNothingSent();
});

it('strips query strings from download exception messages', function (): void {
    Http::fake([
        '*' => Http::response('nope', 404),
    ]);

    $client = app(FirecrawlClient::class);

    try {
        $client->downloadBinary('https://cdn.firecrawl.test/shot.png?X-Amz-Signature=TOPSECRET&Expires=999');
        expect(false)->toBeTrue();
    } catch (FirecrawlException $e) {
        expect($e->getMessage())->not->toContain('TOPSECRET')
            ->and($e->getMessage())->not->toContain('X-Amz-Signature')
            ->and($e->getMessage())->toContain('cdn.firecrawl.test/shot.png');
    }
});

it('streams downloads with byte limits and validates MIME type and pixels', function (): void {
    config(['taste.firecrawl.max_bytes' => 100]);

    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'not-image')) {
            return Http::response('plain text, definitely not an image', 200, ['Content-Type' => 'text/plain']);
        }

        return Http::response(hardeningPng(64, 64), 200, ['Content-Type' => 'image/png']);
    });

    $client = app(FirecrawlClient::class);

    expect(fn () => $client->downloadBinary('https://cdn.firecrawl.test/big.png'))
        ->toThrow(FirecrawlException::class, 'maximum download size');

    config(['taste.firecrawl.max_bytes' => 1_000_000]);

    expect(fn () => $client->downloadBinary('https://cdn.firecrawl.test/not-image.png'))
        ->toThrow(FirecrawlException::class);
});

it('rejects images exceeding the decoded-pixel limit', function (): void {
    config(['taste.firecrawl.max_pixels' => 10_000]);

    Http::fake([
        '*' => Http::response(hardeningPng(640, 480), 200, ['Content-Type' => 'image/png']),
    ]);

    expect(fn () => app(FirecrawlClient::class)->downloadBinary('https://cdn.firecrawl.test/huge.png'))
        ->toThrow(FirecrawlException::class, 'decoded-pixel limit');
});

it('validates data URLs by MIME type and size before decoding', function (): void {
    $client = app(FirecrawlClient::class);
    $png = hardeningPng(32, 32);

    expect($client->downloadBinary('data:image/png;base64,'.base64_encode($png)))->toBe($png);

    expect(fn () => $client->downloadBinary('data:text/html;base64,'.base64_encode('<script>x</script>')))
        ->toThrow(FirecrawlException::class, 'MIME type');

    config(['taste.firecrawl.max_bytes' => 16]);

    expect(fn () => $client->downloadBinary('data:image/png;base64,'.base64_encode($png)))
        ->toThrow(FirecrawlException::class, 'maximum download size');
});

it('rejects redirects to disallowed origins', function (): void {
    Http::fake(function (Request $request) {
        if ($request->url() === 'https://cdn.firecrawl.test/redirect.png') {
            return Http::response('', 302, ['Location' => 'https://evil.example.com/shot.png?sig=TOPSECRET']);
        }

        return Http::response(hardeningPng(32, 32), 200, ['Content-Type' => 'image/png']);
    });

    try {
        app(FirecrawlClient::class)->downloadBinary('https://cdn.firecrawl.test/redirect.png');
        expect(false)->toBeTrue();
    } catch (FirecrawlException $e) {
        expect($e->getMessage())->not->toContain('TOPSECRET');
    }
});
