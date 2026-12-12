<?php

declare(strict_types=1);

use App\Services\Taste\Create\Rendering\BrowsershotDirectionRenderer;
use Spatie\Browsershot\Browsershot;

function rendererTempDir(): string
{
    $dir = sys_get_temp_dir().'/taste-renderer-test-'.uniqid();
    mkdir($dir, 0775, true);

    return $dir;
}

it('refuses to render HTML that fails the static allowlist', function (): void {
    $dir = rendererTempDir();
    $htmlPath = $dir.'/index.html';
    file_put_contents($htmlPath, '<!DOCTYPE html><html><head><style>body{}</style><script>alert(1)</script></head><body><h1>Hi</h1></body></html>');

    try {
        app(BrowsershotDirectionRenderer::class)->render($htmlPath, $dir.'/shots');
        $this->fail('Expected the renderer to reject script-bearing HTML.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('static validation');
    } finally {
        @unlink($htmlPath);
        @rmdir($dir);
    }
});

it('enforces the configured HTML byte limit before rendering', function (): void {
    config(['taste.create.render.max_html_bytes' => 32]);
    $dir = rendererTempDir();
    $htmlPath = $dir.'/index.html';
    file_put_contents($htmlPath, '<!DOCTYPE html><html><head><style>body{margin:0}</style></head><body><h1>A real headline</h1></body></html>');

    try {
        app(BrowsershotDirectionRenderer::class)->render($htmlPath, $dir.'/shots');
        $this->fail('Expected the renderer to reject oversized HTML.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('byte');
    } finally {
        @unlink($htmlPath);
        @rmdir($dir);
    }
});

it('builds Browsershot with JavaScript disabled, remote requests blocked, and a timeout', function (): void {
    config(['taste.create.render.timeout_seconds' => 12]);

    $renderer = app(BrowsershotDirectionRenderer::class);
    $method = new ReflectionMethod($renderer, 'makeBrowsershot');
    $method->setAccessible(true);

    $clean = '<!DOCTYPE html><html><head><style>body{margin:0}</style></head><body><h1>Hi</h1></body></html>';
    $browsershot = $method->invoke($renderer, $clean, 1440, 900, false);

    expect($browsershot)->toBeInstanceOf(Browsershot::class);

    $options = new ReflectionProperty(Browsershot::class, 'additionalOptions');
    $options->setAccessible(true);
    $configured = $options->getValue($browsershot);

    expect($configured['disableJavascript'] ?? null)->toBeTrue()
        ->and($configured['blockUrls'] ?? [])->toContain('https://')
        ->and($configured['blockUrls'] ?? [])->toContain('http://')
        ->and($configured['timeout'] ?? null)->toBe(12000);
});
