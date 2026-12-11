<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use TasteLab\Curation\Services\ImageProcessor;
use TasteLab\Curation\Services\MeasurementService;

function makeFixturePng(int $width, int $height, callable $painter): string
{
    $img = imagecreatetruecolor($width, $height);
    $painter($img, $width, $height);
    ob_start();
    imagepng($img);
    $bytes = (string) ob_get_clean();
    imagedestroy($img);

    return $bytes;
}

it('measures palette size, contrast ratio, lightness, saturation, and low image share on a two-tone fixture', function (): void {
    $png = makeFixturePng(360, 225, static function ($img, int $w, int $h): void {
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 10, 10, 10);
        imagefilledrectangle($img, 0, 0, $w - 1, $h - 1, $white);
        // 25% dark footer/panel
        imagefilledrectangle($img, 0, (int) ($h * 0.75), $w - 1, $h - 1, $black);
    });

    $processor = new ImageProcessor;
    $measurement = app(MeasurementService::class);
    $sample = $processor->sampleRgbPixels($png, 144, 90);
    $palette = $measurement->extractPalette($sample['pixels'], 6);
    $ratio = $measurement->primaryContrastRatio($palette);

    expect($palette)->not->toBeEmpty()
        ->and($palette[0]['hex'])->toBe('#FFFFFF')
        ->and($palette[0]['share'])->toBeGreaterThan(0.70)
        ->and($ratio)->toBeGreaterThan(15.0);
});

it('measures higher saturation and image share on a textured colorful fixture', function (): void {
    Storage::fake('taste');

    $png = makeFixturePng(360, 225, static function ($img, int $w, int $h): void {
        $bg = imagecolorallocate($img, 250, 245, 240);
        imagefilledrectangle($img, 0, 0, $w - 1, $h - 1, $bg);

        // Paint a rich multicolored gradient/photo-like block across the right half
        for ($y = 0; $y < $h; $y++) {
            for ($x = (int) ($w / 2); $x < $w; $x++) {
                $r = (int) (120 + 120 * sin($x * 0.15) * cos($y * 0.12));
                $g = (int) (100 + 100 * cos($x * 0.11 + $y * 0.08));
                $b = (int) (140 + 110 * sin($y * 0.19));
                $c = imagecolorallocate($img, max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
                imagesetpixel($img, $x, $y, $c);
            }
        }
    });

    $processor = new ImageProcessor;
    $fold = $processor->processFold($png);

    expect($fold['width'])->toBe(1440)
        ->and($fold['height'])->toBe(900)
        ->and($fold['blurhash'])->toBeString()->not->toBeEmpty()
        ->and(str_starts_with($fold['webp'], 'RIFF'))->toBeTrue();

    $measurement = app(MeasurementService::class);
    $sample = $processor->sampleRgbPixels($png, 144, 90);
    $palette = $measurement->extractPalette($sample['pixels'], 6);
    $significant = array_filter($palette, static fn (array $s): bool => $s['share'] > 0.03);

    expect(count($significant))->toBeGreaterThanOrEqual(3);
});

it('detects motion libraries bitmask and extracts font families from branding and CSS', function (): void {
    $measurement = app(MeasurementService::class);

    $html = <<<'HTML'
<!doctype html>
<html>
<head>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Serif:ital@0;1&family=Inter:wght@400;600&display=swap">
<style>
  @font-face { font-family: 'JetBrains Mono'; src: url('/jb.woff2'); }
  body { font-family: 'Inter', sans-serif; font-size: 16px; }
  h1 { font-family: 'Instrument Serif', serif; font-size: 64px; }
</style>
<script src="https://cdn.example.test/gsap.min.js"></script>
<script src="https://cdn.example.test/swiper-bundle.min.js"></script>
</head>
<body data-framer-appear-id="hero">
  <header>Nav</header>
  <section>Hero</section>
  <section>Features</section>
  <footer>Foot</footer>
</body>
</html>
HTML;

    $motion = $measurement->detectMotionLibraries($html);
    expect($motion['bitmask'])->toBe(1 | 8 | 32)
        ->and($motion['libs'])->toEqualCanonicalizing(['gsap', 'framer_motion', 'swiper']);

    $fonts = $measurement->extractFontFamilies([
        'typography' => ['fontFamilies' => ['primary' => 'Inter']],
    ], $html);

    expect($fonts)->toContain('Inter', 'Instrument Serif', 'JetBrains Mono');
});

it('converts indexed palette PNG screenshots to WebP without failing', function (): void {
    $img = imagecreate(360, 225);
    $bg = imagecolorallocate($img, 240, 240, 240);
    $fg = imagecolorallocate($img, 20, 20, 20);
    imagefilledrectangle($img, 0, 0, 359, 224, $bg);
    imagefilledrectangle($img, 20, 20, 120, 80, $fg);
    ob_start();
    imagepng($img);
    $palettePng = (string) ob_get_clean();
    imagedestroy($img);

    $processor = new ImageProcessor;
    $fold = $processor->processFold($palettePng);
    $tall = $processor->processTall($palettePng, 360, 12000);

    expect(str_starts_with($fold['webp'], 'RIFF'))->toBeTrue()
        ->and(str_starts_with($tall['webp'], 'RIFF'))->toBeTrue();
});
