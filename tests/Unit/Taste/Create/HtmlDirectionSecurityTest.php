<?php

declare(strict_types=1);

use App\Services\Taste\Create\HtmlDirectionValidator;

function directionWithBody(string $body): string
{
    return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Direction</title><style>body{margin:0;color:#111}</style></head><body>'
        .$body
        .'</body></html>';
}

it('accepts static markup with local and inline data assets only', function (): void {
    $validator = app(HtmlDirectionValidator::class);

    $clean = directionWithBody(
        '<header><h1>Real headline for the brief</h1>'
        .'<p>Copy derived from the brief sections.</p>'
        .'<img src="hero.png" alt="Hero">'
        .'<img src="data:image/png;base64,iVBORw0KGgo=" alt="Inline">'
        .'<p><a href="https://example.test/about">About</a> <a href="#work">Work</a></p>'
        .'<svg viewBox="0 0 10 10" aria-hidden="true"><defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient></defs><rect width="10" height="10" fill="url(#g)"/></svg>'
        .'</header>'
    );

    expect($validator->validate($clean))->toBe([]);
});

it('rejects active content that pattern checks miss', function (string $body, string $needle) {
    $validator = app(HtmlDirectionValidator::class);

    $errors = $validator->validate(directionWithBody($body));

    expect(implode(' | ', $errors))->toContain($needle);
})->with([
    'script element' => ['<script>alert(1)</script><h1>Hi</h1>', 'script'],
    'event handler attribute' => ['<p onclick="alert(1)">Hi</p>', 'onclick'],
    'image error handler' => ['<img src="x.png" onerror="alert(1)"><h1>Hi</h1>', 'onerror'],
    'javascript link' => ['<a href="javascript:alert(1)">Click</a><h1>Hi</h1>', 'disallowed'],
    'iframe' => ['<iframe src="https://evil.test"></iframe><h1>Hi</h1>', 'iframe'],
    'iframe srcdoc' => ['<iframe srcdoc="<script>alert(1)</script>"></iframe><h1>Hi</h1>', 'iframe'],
    'object element' => ['<object data="evil.svg"></object><h1>Hi</h1>', 'object'],
    'embed element' => ['<embed src="evil.swf"><h1>Hi</h1>', 'embed'],
    'base element' => ['<base href="https://evil.test/"><h1>Hi</h1>', 'base'],
    'form element' => ['<form action="https://evil.test/collect"><h1>Hi</h1></form>', 'form'],
]);

it('rejects remote loads per case', function (string $body, string $needle): void {
    $validator = app(HtmlDirectionValidator::class);

    $errors = $validator->validate(directionWithBody($body));

    expect(implode(' | ', $errors))->toContain($needle);
})->with([
    'remote image' => ['<img src="https://cdn.test/x.png"><h1>Hi</h1>', 'src'],
    'protocol relative image' => ['<img src="//cdn.test/x.png"><h1>Hi</h1>', 'src'],
    'remote stylesheet link' => ['<link href="https://cdn.test/a.css" rel="stylesheet"><h1>Hi</h1>', 'link'],
    'google fonts link is remote' => ['<link href="https://fonts.googleapis.com/css2?family=Inter" rel="stylesheet"><h1>Hi</h1>', 'link'],
    'data html image' => ['<img src="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=="><h1>Hi</h1>', 'src'],
    'data svg image' => ['<img src="data:image/svg+xml;base64,PHN2Zz8+"><h1>Hi</h1>', 'src'],
    'path traversal local image' => ['<img src="../secret.png"><h1>Hi</h1>', 'src'],
    'video poster remote' => ['<video poster="https://cdn.test/p.png"></video><h1>Hi</h1>', 'poster'],
    'style attribute remote url' => ['<p style="background:url(https://cdn.test/bg.png)">Hi</p>', 'style'],
]);

it('rejects dangerous CSS and SVG constructs', function (): void {
    $validator = app(HtmlDirectionValidator::class);

    $html = '<!DOCTYPE html><html><head><style>@import "https://cdn.test/a.css"; body{background:url(javascript:alert(1))}</style></head><body>'
        .'<svg><script>alert(1)</script><a href="javascript:alert(1)"><text>Hi</text></a>'
        .'<image href="https://cdn.test/x.png"/><foreignObject><div>Hi</div></foreignObject></svg>'
        .'<h1>Hi</h1></body></html>';

    $errors = implode(' | ', $validator->validate($html));

    expect($errors)->toContain('CSS')
        ->and($errors)->toContain('script');
});

it('rejects meta refresh pivots', function (): void {
    $validator = app(HtmlDirectionValidator::class);

    $html = '<!DOCTYPE html><html><head><meta http-equiv="refresh" content="0;url=https://evil.test"><style>body{}</style></head><body><h1>Hi</h1></body></html>';

    expect(implode(' | ', $validator->validate($html)))->toContain('http-equiv');
});
