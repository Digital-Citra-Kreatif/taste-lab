<?php

declare(strict_types=1);

use TasteLab\Ai\Logging\AiCallLogger;

it('redacts signed-URL parameters and common key formats', function (): void {
    $text = implode(' ', [
        'GET https://bucket.example.com/shot.png?X-Amz-Signature=abc123secret&X-Amz-Credential=AKIAIOSODNN7EXAMPLE&Expires=1899999999&sig=zzz',
        'token=supersecrettoken',
        'api_key=hardcoded-secret',
        'password: hunter2hunter2',
        'Authorization: Basic dXNlcjpwYXNz',
        'Bearer abc.def-123',
        'sk-or-v1-0123456789abcdef',
        'sk-ant-api03-abcdefghijklmnopqrstuvwxyz',
        'sk-1234567890abcdefghijklmnop',
        'fc-0123456789abcdefghijklmnop',
        'AKIAIOSODNN7EXAMPLE',
        'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.signaturepart',
        'ghp_1234567890abcdefghijklmnopqrstuv',
        'data:image/png;base64,AAAA',
    ]);

    $redacted = AiCallLogger::redact($text);

    foreach (['abc123secret', 'AKIAIOSODNN7EXAMPLE', '1899999999', 'supersecrettoken', 'hardcoded-secret', 'hunter2hunter2', 'dXNlcjpwYXNz', '0123456789abcdef', 'abcdefghijklmnopqrstuvwxyz', '1234567890abcdefghijklmnop', 'eyJhbGciOiJIUzI1NiJ9', 'ghp_1234567890', 'AAAA'] as $secret) {
        expect($redacted)->not->toContain($secret);
    }

    expect($redacted)->toContain('[REDACTED]')
        ->and($redacted)->toContain('bucket.example.com/shot.png')
        ->and($redacted)->toContain('[base64-image]');
});

it('keeps non-secret URL parameters readable', function (): void {
    $redacted = AiCallLogger::redact('https://cdn.example.com/a.png?width=800&height=600&token=sekrit');

    expect($redacted)->toContain('width=800')
        ->and($redacted)->toContain('height=600')
        ->and($redacted)->not->toContain('sekrit');
});
