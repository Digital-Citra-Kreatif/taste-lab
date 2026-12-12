<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use App\Enums\Taste\AttributeSource;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\TaxonomyAttribute;
use DOMDocument;
use DOMXPath;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Decisions\DecisionsRunner;
use TasteLab\Ai\Exceptions\BudgetExceededException;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Curation\Data\FontLookup;
use TasteLab\Curation\Exceptions\CurationException;
use TasteLab\Decisions\Facades\Decisions;
use Throwable;

/**
 * Computes deterministic visual, typographic, structural, and motion measurements
 * from captured HTML, branding JSON, and screenshots (SPEC §6.5).
 */
final class MeasurementService
{
    /** @var array<string, array{bit: int, patterns: list<string>}> */
    private const array MOTION_SIGNATURES = [
        'gsap' => ['bit' => 1, 'patterns' => ['gsap', 'greensock', 'scrolltrigger', 'tweenmax', 'tweenlite']],
        'lottie' => ['bit' => 2, 'patterns' => ['lottie', 'bodymovin', 'dotlottie']],
        'threejs' => ['bit' => 4, 'patterns' => ['three.min.js', 'three.module', 'threejs', 'three.webglrenderer', '@react-three/fiber']],
        'framer_motion' => ['bit' => 8, 'patterns' => ['framer-motion', 'data-framer-appear-id', 'data-framer-name', 'framermotion']],
        'locomotive' => ['bit' => 16, 'patterns' => ['locomotive-scroll', 'locomotivescroll', 'data-scroll-container']],
        'swiper' => ['bit' => 32, 'patterns' => ['swiper-container', 'swiper-wrapper', 'swiper-slide', 'swiper.min.js', 'swiper-bundle']],
    ];

    public function __construct(
        private readonly ImageProcessor $images,
        private readonly FontLookup $fontLookup,
        private readonly DecisionsRunner $decisions,
    ) {}

    public function measure(Design $design, ?DesignCapture $capture = null): DesignCapture
    {
        $capture ??= $design->currentCapture;
        if (! $capture instanceof DesignCapture) {
            throw new CurationException("Design [{$design->id}] has no capture to measure.");
        }

        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));

        $foldBytes = $this->readCaptureFile($disk, $capture->fold_path)
            ?? $this->readCaptureFile($disk, $capture->firecrawl_meta['fold_png_path'] ?? null);

        if ($foldBytes === null) {
            throw new CurationException("Fold screenshot missing for capture [{$capture->id}].");
        }

        $rawHtml = $this->readHtml($disk, $capture->html_path);
        $branding = is_array($capture->branding) ? $capture->branding : [];

        // 1. Pixel sampling, k-means palette, lightness, saturation, contrast, image share
        $sample = $this->images->sampleRgbPixels($foldBytes, 144, 90);
        $palette = $this->extractPalette($sample['pixels'], 6);
        [$meanLightness, $meanSaturation] = $this->meanLightnessAndSaturation($sample['pixels']);
        $contrastRatio = $this->primaryContrastRatio($palette);
        $paletteSize = $this->countSignificantColors($palette, 0.03);
        $imageShare = $this->estimateImageShare($sample['pixels'], $sample['width'], $sample['height']);

        // 2. Fonts & serif share (lookup table + Decisions fallback for unknown families)
        $fontDetails = $this->analyzeFonts($design, $capture, $branding, $rawHtml);

        // 3. Type ratio
        $typeRatio = $this->estimateTypeRatio($branding, $rawHtml);

        // 4. Page length & section count
        $pageLength = $this->measurePageLength($disk, $capture);
        $sectionCount = $this->countSections($rawHtml);

        // 5. Motion libraries
        $motion = $this->detectMotionLibraries($rawHtml);

        $measured = [
            'perceptual_hash' => self::perceptualHash($sample['pixels'], $sample['width'], $sample['height']),
            'm_palette_size' => $paletteSize,
            'm_lightness' => round($meanLightness, 4),
            'm_saturation' => round($meanSaturation, 4),
            'm_contrast_ratio' => round($contrastRatio, 2),
            'm_font_count' => $fontDetails['count'],
            'm_serif_share' => round($fontDetails['serif_share'], 4),
            'm_type_ratio' => round($typeRatio, 2),
            'm_page_length' => $pageLength,
            'm_section_count' => $sectionCount,
            'm_image_share' => round($imageShare, 4),
            'm_motion_libs' => $motion['bitmask'],
            'palette' => $palette,
            'branding_colors' => is_array($branding['colors'] ?? null) ? $branding['colors'] : null,
            'fonts' => $fontDetails['families'],
            'unknown_fonts_unresolved' => $fontDetails['unresolved'],
            'motion_libs' => $motion,
        ];

        $capture->forceFill(['measured' => $measured])->save();

        $taxonomyVersion = (int) (TaxonomyAttribute::query()->max('version') ?? 1);

        $attributeValues = [
            'm_palette_size' => $measured['m_palette_size'],
            'm_lightness' => $measured['m_lightness'],
            'm_saturation' => $measured['m_saturation'],
            'm_contrast_ratio' => $measured['m_contrast_ratio'],
            'm_font_count' => $measured['m_font_count'],
            'm_serif_share' => $measured['m_serif_share'],
            'm_type_ratio' => $measured['m_type_ratio'],
            'm_page_length' => $measured['m_page_length'],
            'm_section_count' => $measured['m_section_count'],
            'm_image_share' => $measured['m_image_share'],
            'm_motion_libs' => $measured['m_motion_libs'],
        ];

        foreach ($attributeValues as $key => $val) {
            DesignAttribute::query()->updateOrCreate(
                [
                    'design_id' => $design->id,
                    'attribute_key' => $key,
                    'taxonomy_version' => $taxonomyVersion,
                    'source' => AttributeSource::Measured->value,
                ],
                [
                    'capture_id' => $capture->id,
                    'distribution' => null,
                    'value' => (string) $val,
                    'confidence' => 1.0,
                    'model' => null,
                ],
            );
        }

        return $capture;
    }

    /**
     * Compact human/model-readable summary of a capture's measured facts.
     * Used as the text-only input in ember-only mode (Meta Ember vision on
     * real screenshots times out; see AiProfile) and wherever a textual
     * description of the capture is needed without attaching images.
     */
    public static function factsSummary(DesignCapture $capture): string
    {
        $measured = is_array($capture->measured) ? $capture->measured : [];
        $lines = ['Measured facts (from pixels, HTML and CSS; no screenshot attached):'];

        $title = is_array($capture->firecrawl_meta) ? ($capture->firecrawl_meta['title'] ?? null) : null;
        if (is_string($title) && trim($title) !== '') {
            $lines[] = '- Page title: '.trim($title);
        }

        $palette = is_array($measured['palette'] ?? null) ? $measured['palette'] : [];
        if ($palette !== []) {
            $swatches = [];
            foreach (array_slice($palette, 0, 6) as $swatch) {
                if (is_array($swatch) && is_string($swatch['hex'] ?? null)) {
                    $share = is_numeric($swatch['share'] ?? null) ? (int) round(((float) $swatch['share']) * 100) : 0;
                    $swatches[] = $swatch['hex'].' ('.$share.'%)';
                }
            }
            if ($swatches !== []) {
                $lines[] = '- Dominant palette: '.implode(', ', $swatches);
            }
        }

        $colorFacts = [];
        foreach ([
            'mean lightness' => $measured['m_lightness'] ?? null,
            'mean saturation' => $measured['m_saturation'] ?? null,
            'contrast ratio' => $measured['m_contrast_ratio'] ?? null,
            'palette size' => $measured['m_palette_size'] ?? null,
        ] as $label => $value) {
            if (is_numeric($value)) {
                $colorFacts[] = "{$label} ".(is_float($value) ? rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') : (string) $value);
            }
        }
        if ($colorFacts !== []) {
            $lines[] = '- Colour: '.implode(', ', $colorFacts);
        }

        $fonts = is_array($measured['fonts'] ?? null) ? $measured['fonts'] : [];
        if ($fonts !== []) {
            $labels = [];
            foreach ($fonts as $font) {
                if (is_array($font) && is_string($font['name'] ?? null)) {
                    $labels[] = $font['name'].(! empty($font['category']) && $font['category'] !== 'unknown' ? ' ('.$font['category'].')' : '');
                }
            }
            if ($labels !== []) {
                $lines[] = '- Fonts: '.implode(', ', $labels);
            }
        }

        $typeFacts = [];
        foreach ([
            'serif share' => $measured['m_serif_share'] ?? null,
            'heading/body type ratio' => $measured['m_type_ratio'] ?? null,
        ] as $label => $value) {
            if (is_numeric($value)) {
                $typeFacts[] = "{$label} ".rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
            }
        }
        if ($typeFacts !== []) {
            $lines[] = '- Typography: '.implode(', ', $typeFacts);
        }

        $structureFacts = [];
        foreach ([
            'page length px' => $measured['m_page_length'] ?? null,
            'sections' => $measured['m_section_count'] ?? null,
            'image share' => $measured['m_image_share'] ?? null,
        ] as $label => $value) {
            if (is_numeric($value)) {
                $structureFacts[] = "{$label} ".(is_int($value) ? (string) $value : rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.'));
            }
        }
        if ($structureFacts !== []) {
            $lines[] = '- Structure: '.implode(', ', $structureFacts);
        }

        $motion = is_array($measured['motion_libs'] ?? null) ? ($measured['motion_libs']['libs'] ?? null) : null;
        if (is_array($motion) && $motion !== []) {
            $lines[] = '- Motion libraries: '.implode(', ', array_map(static fn (mixed $lib): string => is_string($lib) ? $lib : '', $motion));
        }

        $brandColors = is_array($measured['branding_colors'] ?? null) ? $measured['branding_colors'] : [];
        if ($brandColors !== []) {
            $values = [];
            foreach (array_slice($brandColors, 0, 8) as $color) {
                if (is_string($color)) {
                    $values[] = $color;
                } elseif (is_array($color) && is_string($color['value'] ?? null)) {
                    $values[] = $color['value'];
                }
            }
            if ($values !== []) {
                $lines[] = '- Brand colours (from site CSS/branding data): '.implode(', ', $values);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * 64-bit average perceptual hash (8x8 luminance blocks vs overall mean),
     * hex-encoded. Used for embedding-free dedupe in ember-only mode.
     *
     * @param  list<array{int, int, int}>  $pixels
     */
    public static function perceptualHash(array $pixels, int $width, int $height): string
    {
        if ($pixels === [] || $width <= 0 || $height <= 0) {
            return str_repeat('0', 16);
        }

        $blocksX = 8;
        $blocksY = 8;
        $blockMeans = [];

        for ($by = 0; $by < $blocksY; $by++) {
            for ($bx = 0; $bx < $blocksX; $bx++) {
                $x0 = intdiv($bx * $width, $blocksX);
                $x1 = max($x0 + 1, intdiv(($bx + 1) * $width, $blocksX));
                $y0 = intdiv($by * $height, $blocksY);
                $y1 = max($y0 + 1, intdiv(($by + 1) * $height, $blocksY));

                $sum = 0.0;
                $count = 0;
                for ($y = $y0; $y < min($y1, $height); $y++) {
                    for ($x = $x0; $x < min($x1, $width); $x++) {
                        $p = $pixels[$y * $width + $x] ?? null;
                        if ($p === null) {
                            continue;
                        }
                        $sum += (299 * $p[0] + 587 * $p[1] + 114 * $p[2]) / 1000.0;
                        $count++;
                    }
                }

                $blockMeans[] = $count > 0 ? $sum / $count : 0.0;
            }
        }

        $mean = array_sum($blockMeans) / max(1, count($blockMeans));
        $bits = '';
        foreach ($blockMeans as $blockMean) {
            $bits .= $blockMean >= $mean ? '1' : '0';
        }

        $hex = '';
        for ($i = 0; $i < 64; $i += 4) {
            $hex .= dechex((int) bindec(substr($bits, $i, 4)));
        }

        return $hex;
    }

    /**
     * Hamming distance between two 16-hex-char perceptual hashes (0..64),
     * or null when either hash is malformed.
     */
    public static function perceptualHashDistance(string $a, string $b): ?int
    {
        if (strlen($a) !== 16 || strlen($b) !== 16 || ! ctype_xdigit($a) || ! ctype_xdigit($b)) {
            return null;
        }

        $distance = 0;
        for ($i = 0; $i < 16; $i++) {
            $xor = hexdec($a[$i]) ^ hexdec($b[$i]);
            for ($bit = 0; $bit < 4; $bit++) {
                if (($xor >> $bit) & 1) {
                    $distance++;
                }
            }
        }

        return $distance;
    }

    /**
     * Deterministic k-means palette extraction (k=6) over sampled RGB pixels.
     *
     * @param  list<array{int, int, int}>  $pixels
     * @return list<array{hex: string, rgb: array{int, int, int}, hsl: array{float, float, float}, oklch: array{float, float, float}, share: float}>
     */
    public function extractPalette(array $pixels, int $k = 6): array
    {
        if ($pixels === [] || $k <= 0) {
            return [];
        }

        // Quantile initialization along luminance for 100% determinism
        $sorted = $pixels;
        usort($sorted, static fn (array $a, array $b): int => (299 * $a[0] + 587 * $a[1] + 114 * $a[2]) <=> (299 * $b[0] + 587 * $b[1] + 114 * $b[2]));

        $total = count($sorted);
        $centroids = [];
        for ($i = 0; $i < $k; $i++) {
            $idx = min($total - 1, (int) floor((($i + 0.5) / $k) * $total));
            $centroids[] = [(float) $sorted[$idx][0], (float) $sorted[$idx][1], (float) $sorted[$idx][2]];
        }

        $assignments = array_fill(0, $total, 0);

        for ($iter = 0; $iter < 15; $iter++) {
            $changed = false;
            $sumsR = array_fill(0, $k, 0.0);
            $sumsG = array_fill(0, $k, 0.0);
            $sumsB = array_fill(0, $k, 0.0);
            $counts = array_fill(0, $k, 0);

            foreach ($pixels as $pIdx => [$r, $g, $b]) {
                $bestCluster = 0;
                $bestDist = INF;

                for ($c = 0; $c < $k; $c++) {
                    $dr = $r - $centroids[$c][0];
                    $dg = $g - $centroids[$c][1];
                    $db = $b - $centroids[$c][2];
                    $dist = $dr * $dr + $dg * $dg + $db * $db;

                    if ($dist < $bestDist) {
                        $bestDist = $dist;
                        $bestCluster = $c;
                    }
                }

                if ($assignments[$pIdx] !== $bestCluster) {
                    $assignments[$pIdx] = $bestCluster;
                    $changed = true;
                }

                $sumsR[$bestCluster] += $r;
                $sumsG[$bestCluster] += $g;
                $sumsB[$bestCluster] += $b;
                $counts[$bestCluster]++;
            }

            for ($c = 0; $c < $k; $c++) {
                if ($counts[$c] > 0) {
                    $centroids[$c] = [
                        $sumsR[$c] / $counts[$c],
                        $sumsG[$c] / $counts[$c],
                        $sumsB[$c] / $counts[$c],
                    ];
                }
            }

            if (! $changed) {
                break;
            }
        }

        $counts = array_fill(0, $k, 0);
        foreach ($assignments as $cluster) {
            $counts[$cluster]++;
        }

        $palette = [];
        for ($c = 0; $c < $k; $c++) {
            if ($counts[$c] === 0) {
                continue;
            }

            $r = max(0, min(255, (int) round($centroids[$c][0])));
            $g = max(0, min(255, (int) round($centroids[$c][1])));
            $b = max(0, min(255, (int) round($centroids[$c][2])));
            $share = $counts[$c] / $total;

            $palette[] = [
                'hex' => sprintf('#%02X%02X%02X', $r, $g, $b),
                'rgb' => [$r, $g, $b],
                'hsl' => $this->rgbToHsl($r, $g, $b),
                'oklch' => $this->rgbToOklch($r, $g, $b),
                'share' => round($share, 4),
            ];
        }

        usort($palette, static fn (array $a, array $b): int => $b['share'] <=> $a['share']);

        return $palette;
    }

    /**
     * @param  list<array{hex: string, rgb: array{int, int, int}, hsl: array{float, float, float}, oklch: array{float, float, float}, share: float}>  $palette
     */
    public function primaryContrastRatio(array $palette): float
    {
        if (count($palette) < 2) {
            return 1.0;
        }

        $l1 = $this->relativeLuminance(...$palette[0]['rgb']);
        $l2 = $this->relativeLuminance(...$palette[1]['rgb']);

        $lighter = max($l1, $l2);
        $darker = min($l1, $l2);

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    /**
     * @param  list<array{int, int, int}>  $pixels
     * @return array{float, float}
     */
    private function meanLightnessAndSaturation(array $pixels): array
    {
        if ($pixels === []) {
            return [0.5, 0.0];
        }

        $lightnessSum = 0.0;
        $saturationSum = 0.0;
        $count = count($pixels);

        foreach ($pixels as [$r, $g, $b]) {
            [, $s, $l] = $this->rgbToHsl($r, $g, $b);
            $lightnessSum += $l;
            $saturationSum += $s;
        }

        return [$lightnessSum / $count, $saturationSum / $count];
    }

    /**
     * @param  list<array{share: float}>  $palette
     */
    private function countSignificantColors(array $palette, float $minShare): int
    {
        $count = 0;
        foreach ($palette as $swatch) {
            if ($swatch['share'] > $minShare) {
                $count++;
            }
        }

        return max(1, min(6, $count));
    }

    /**
     * Estimate share of fold area containing imagery/media vs flat colour or text
     * using local block colour diversity and background dominance.
     *
     * @param  list<array{int, int, int}>  $pixels
     */
    private function estimateImageShare(array $pixels, int $width, int $height): float
    {
        if ($pixels === [] || $width < 9 || $height < 9) {
            return 0.0;
        }

        $blockSize = 9;
        $cols = intdiv($width, $blockSize);
        $rows = intdiv($height, $blockSize);
        $totalBlocks = $cols * $rows;
        $imageBlocks = 0;

        for ($by = 0; $by < $rows; $by++) {
            for ($bx = 0; $bx < $cols; $bx++) {
                $quantizedCounts = [];
                $rSum = 0;
                $gSum = 0;
                $bSum = 0;
                $blockPixels = [];

                for ($dy = 0; $dy < $blockSize; $dy++) {
                    $y = $by * $blockSize + $dy;
                    for ($dx = 0; $dx < $blockSize; $dx++) {
                        $x = $bx * $blockSize + $dx;
                        $p = $pixels[$y * $width + $x];
                        $blockPixels[] = $p;
                        $rSum += $p[0];
                        $gSum += $p[1];
                        $bSum += $p[2];

                        $qKey = (($p[0] >> 4) << 8) | (($p[1] >> 4) << 4) | ($p[2] >> 4);
                        $quantizedCounts[$qKey] = ($quantizedCounts[$qKey] ?? 0) + 1;
                    }
                }

                $n = count($blockPixels);
                $rMean = $rSum / $n;
                $gMean = $gSum / $n;
                $bMean = $bSum / $n;

                $varSum = 0.0;
                foreach ($blockPixels as [$r, $g, $b]) {
                    $varSum += ($r - $rMean) ** 2 + ($g - $gMean) ** 2 + ($b - $bMean) ** 2;
                }
                $variance = $varSum / $n;

                // Flat background / pure solid fill
                if ($variance < 45.0) {
                    continue;
                }

                $uniqueQuantized = count($quantizedCounts);
                $maxBucketShare = max($quantizedCounts) / $n;

                // Crisp text over a solid background tends to have high modal background share
                // and a limited set of quantized colors; rich photographic/illustration areas
                // have higher colour diversity and lower modal background dominance.
                if ($uniqueQuantized >= 12 && $maxBucketShare < 0.55) {
                    $imageBlocks++;
                } elseif ($uniqueQuantized >= 18) {
                    $imageBlocks++;
                }
            }
        }

        return $imageBlocks / $totalBlocks;
    }

    /**
     * @param  array<string, mixed>  $branding
     * @return array{count: int, serif_share: float, families: list<array{name: string, category: string, source: string}>, unresolved: list<string>}
     */
    private function analyzeFonts(Design $design, DesignCapture $capture, array $branding, string $rawHtml): array
    {
        $rawFamilies = $this->extractFontFamilies($branding, $rawHtml);
        $classified = [];
        $unresolved = [];
        $foldImagePath = null;
        $unknownClassifications = 0;
        $maxUnknownClassifications = max(0, (int) config('taste.curation.max_unknown_font_classifications', 8));

        foreach ($rawFamilies as $family) {
            $category = $this->fontLookup->classify($family);
            $source = 'lookup';

            if ($category === null && $unknownClassifications >= $maxUnknownClassifications) {
                // Font-heavy pages (e.g. type foundries) can carry dozens of
                // unknown families; classifying every one via AI blows the
                // measure job timeout. Beyond the cap they stay unresolved.
                $category = 'unknown';
                $source = 'unresolved';
                $unresolved[] = $family;
            }

            if ($category === null) {
                $unknownClassifications++;
                $foldImagePath ??= CaptureService::resolveFoldPngPath($capture);
                $resolved = $this->classifyUnknownFont($design, $family, $foldImagePath);
                if ($resolved !== null) {
                    $category = $resolved;
                    $source = 'decisions';
                } else {
                    $category = 'unknown';
                    $source = 'unresolved';
                    $unresolved[] = $family;
                }
            }

            $classified[] = [
                'name' => $family,
                'category' => $category,
                'source' => $source,
            ];
        }

        $knownCount = 0;
        $serifCount = 0;
        foreach ($classified as $item) {
            if ($item['category'] !== 'unknown') {
                $knownCount++;
                if ($item['category'] === 'serif') {
                    $serifCount++;
                }
            }
        }

        return [
            'count' => count($classified),
            'serif_share' => $knownCount > 0 ? $serifCount / $knownCount : 0.0,
            'families' => $classified,
            'unresolved' => $unresolved,
        ];
    }

    /**
     * @param  array<string, mixed>  $branding
     * @return list<string>
     */
    public function extractFontFamilies(array $branding, string $rawHtml): array
    {
        $found = [];

        $addFamily = static function (string $name) use (&$found): void {
            $normalized = FontLookup::canonicalBaseName($name) ?? FontLookup::normalizeName($name);
            if ($normalized === null || FontLookup::isGenericOrIgnored($normalized)) {
                return;
            }

            if (! isset($found[$normalized])) {
                $cleanLabel = html_entity_decode(trim($name, " \t\n\r\0\x0B\"'"), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $cleanLabel = trim((string) (preg_replace('/&#\d+;?/', '', $cleanLabel) ?? $cleanLabel));
                $found[$normalized] = $cleanLabel !== '' ? $cleanLabel : $normalized;
            }
        };

        // 1. Firecrawl branding fontFamilies & fonts
        $fontFamilies = $branding['typography']['fontFamilies'] ?? [];
        if (is_array($fontFamilies)) {
            foreach ($fontFamilies as $family) {
                if (is_string($family)) {
                    $addFamily($family);
                }
            }
        }

        $brandingFonts = $branding['fonts'] ?? [];
        if (is_array($brandingFonts)) {
            foreach ($brandingFonts as $entry) {
                if (is_array($entry) && is_string($entry['family'] ?? null)) {
                    $addFamily($entry['family']);
                } elseif (is_string($entry)) {
                    $addFamily($entry);
                }
            }
        }

        $fontStacks = $branding['typography']['fontStacks'] ?? [];
        if (is_array($fontStacks)) {
            foreach ($fontStacks as $stack) {
                if (! is_array($stack)) {
                    continue;
                }
                foreach ($stack as $candidate) {
                    if (is_string($candidate) && ! FontLookup::isGenericOrIgnored($candidate)) {
                        $addFamily($candidate);
                        break; // primary family of each stack only
                    }
                }
            }
        }

        // 2. Google Fonts <link> URLs in rawHtml
        if ($rawHtml !== '' && preg_match_all('/fonts\.googleapis\.com\/css2?\?([^"\'>\s]+)/i', $rawHtml, $gfMatches)) {
            foreach ($gfMatches[1] as $query) {
                $decodedQuery = html_entity_decode($query, ENT_QUOTES);
                if (preg_match_all('/(?:^|&)family=([^&:]+)/i', $decodedQuery, $famMatches)) {
                    foreach ($famMatches[1] as $fam) {
                        $addFamily(urldecode(str_replace('+', ' ', $fam)));
                    }
                }
            }
        }

        // 3. @font-face declarations in HTML/CSS
        $decodedCssHtml = $rawHtml !== '' ? html_entity_decode($rawHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        if ($decodedCssHtml !== '' && preg_match_all('/@font-face\s*\{[^}]*?font-family\s*:\s*([^;}\n]+)/is', $decodedCssHtml, $ffMatches)) {
            foreach ($ffMatches[1] as $fam) {
                $addFamily($fam);
            }
        }

        // 4. Inline CSS font-family declarations (primary family of stack)
        if ($decodedCssHtml !== '' && preg_match_all('/font-family\s*:\s*([^;}\n<>{}]+)/i', $decodedCssHtml, $cssMatches)) {
            foreach ($cssMatches[1] as $stackStr) {
                foreach (explode(',', $stackStr) as $part) {
                    $trimmed = trim($part, " \t\n\r\0\x0B\"'");
                    if ($trimmed === '' || FontLookup::isGenericOrIgnored($trimmed)) {
                        continue;
                    }
                    $addFamily($trimmed);
                    break;
                }
            }
        }

        return array_values($found);
    }

    private function classifyUnknownFont(Design $design, string $family, ?string $foldImagePath): ?string
    {
        try {
            $builder = Decisions::state([
                'font_family' => $family,
                'url' => $design->url,
                'task' => 'Classify this web font family visible on the page into serif, sans, mono, or display.',
            ])->choice(
                'font_category',
                "Based on the font family name '{$family}' and the website screenshot, classify this typeface family.",
                [
                    'serif' => 'Serif typeface (with finishing strokes/serifs)',
                    'sans' => 'Sans-serif typeface (grotesque, geometric, or humanist without serifs)',
                    'mono' => 'Monospace / fixed-width typeface',
                    'display' => 'Display, script, decorative, or expressive novelty typeface',
                ],
            );

            // Ember-only mode is text-only (Meta vision on screenshots times
            // out), so classify from the family name alone.
            if (! AiProfile::isEmberOnly() && $foldImagePath !== null && is_file($foldImagePath)) {
                $builder->imageFromPath($foldImagePath);
            }

            $result = $this->decisions->send(
                $builder,
                task: 'font_classify',
                related: $design,
                scope: AiCall::SCOPE_CURATION,
            );

            return $result->response->choice('font_category')->choice;
        } catch (BudgetExceededException $e) {
            throw $e;
        } catch (Throwable) {
            // Gracefully degrade when AI credits are unavailable (e.g. HTTP 402 in capture/measure runs).
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $branding
     */
    private function estimateTypeRatio(array $branding, string $rawHtml): float
    {
        $fontSizes = is_array($branding['typography']['fontSizes'] ?? null)
            ? $branding['typography']['fontSizes']
            : [];

        $bodyPx = $this->parseCssLengthToPx((string) ($fontSizes['body'] ?? $fontSizes['p'] ?? ''), 16.0) ?? 16.0;
        $headingCandidates = [];

        foreach (['h1', 'h2', 'h3', 'display', 'hero'] as $key) {
            if (isset($fontSizes[$key]) && is_string($fontSizes[$key])) {
                $px = $this->parseCssLengthToPx($fontSizes[$key], $bodyPx);
                if ($px !== null && $px > 0) {
                    $headingCandidates[] = $px;
                }
            }
        }

        // Also inspect CSS rules for body and h1/hero font-size
        if ($rawHtml !== '') {
            if (preg_match('/(?:body|html)\s*\{[^}]*?font-size\s*:\s*([^;}\n]+)/is', $rawHtml, $bodyMatch)) {
                $parsedBody = $this->parseCssLengthToPx($bodyMatch[1], 16.0);
                if ($parsedBody !== null && $parsedBody >= 10.0 && $parsedBody <= 32.0) {
                    $bodyPx = $parsedBody;
                }
            }

            if (preg_match_all('/(?:h1|\.hero[^{]*|\[class\*=["\']?hero[^}]*)\{[^}]*?font-size\s*:\s*([^;}\n]+)/is', $rawHtml, $hMatches)) {
                foreach ($hMatches[1] as $val) {
                    $px = $this->parseCssLengthToPx($val, $bodyPx);
                    if ($px !== null && $px > 0) {
                        $headingCandidates[] = $px;
                    }
                }
            }
        }

        if ($headingCandidates === []) {
            return 1.0;
        }

        $maxHeading = max($headingCandidates);
        $ratio = $maxHeading / max(10.0, $bodyPx);

        return max(1.0, min(12.0, $ratio));
    }

    private function parseCssLengthToPx(string $value, float $basePx): ?float
    {
        $val = strtolower(trim($value));
        if ($val === '') {
            return null;
        }

        if (preg_match('/clamp\(\s*([^,]+),\s*([^,]+),\s*([^)]+)\)/i', $val, $clamp) === 1) {
            $min = $this->parseCssLengthToPx($clamp[1], $basePx);
            $pref = $this->parseCssLengthToPx($clamp[2], $basePx);
            $max = $this->parseCssLengthToPx($clamp[3], $basePx);
            if ($min !== null && $max !== null && $pref !== null) {
                return max($min, min($max, $pref));
            }
            if ($max !== null) {
                return $max;
            }
        }

        if (preg_match('/([\d.]+)\s*px/i', $val, $m) === 1) {
            return (float) $m[1];
        }
        if (preg_match('/([\d.]+)\s*rem/i', $val, $m) === 1) {
            return (float) $m[1] * 16.0;
        }
        if (preg_match('/([\d.]+)\s*em/i', $val, $m) === 1) {
            return (float) $m[1] * $basePx;
        }
        if (preg_match('/([\d.]+)\s*vw/i', $val, $m) === 1) {
            return ((float) $m[1] / 100.0) * 1440.0;
        }

        return null;
    }

    /**
     * @param  Filesystem  $disk
     */
    private function measurePageLength($disk, DesignCapture $capture): int
    {
        if (isset($capture->firecrawl_meta['full_size'][1]) && is_numeric($capture->firecrawl_meta['full_size'][1])) {
            return (int) $capture->firecrawl_meta['full_size'][1];
        }

        $bytes = $this->readCaptureFile($disk, $capture->full_path);
        if ($bytes !== null) {
            return $this->images->imageHeight($bytes);
        }

        return 900;
    }

    private function countSections(string $rawHtml): int
    {
        if (trim($rawHtml) === '') {
            return 1;
        }

        $dom = new DOMDocument;
        @$dom->loadHTML($rawHtml);
        $xpath = new DOMXPath($dom);

        $nodes = $xpath->query(
            '//section | //header[not(ancestor::section)] | //main[not(ancestor::section)] | //footer[not(ancestor::section)] | //*[@role="region" and not(self::section)]'
        );

        $count = $nodes !== false ? $nodes->length : 0;

        return max(1, $count);
    }

    /**
     * @return array{bitmask: int, libs: list<string>}
     */
    public function detectMotionLibraries(string $rawHtml): array
    {
        if ($rawHtml === '') {
            return ['bitmask' => 0, 'libs' => []];
        }

        $haystack = strtolower($rawHtml);
        $bitmask = 0;
        $libs = [];

        foreach (self::MOTION_SIGNATURES as $name => $spec) {
            foreach ($spec['patterns'] as $pattern) {
                if (str_contains($haystack, $pattern)) {
                    $bitmask |= $spec['bit'];
                    $libs[] = $name;
                    break;
                }
            }
        }

        return [
            'bitmask' => $bitmask,
            'libs' => $libs,
        ];
    }

    /**
     * @param  Filesystem  $disk
     */
    private function readCaptureFile($disk, mixed $path): ?string
    {
        if (! is_string($path) || $path === '' || ! $disk->exists($path)) {
            return null;
        }

        return $disk->get($path);
    }

    /**
     * @param  Filesystem  $disk
     */
    private function readHtml($disk, ?string $htmlPath): string
    {
        $bytes = $this->readCaptureFile($disk, $htmlPath);
        if ($bytes === null || $bytes === '') {
            return '';
        }

        $decoded = @gzdecode($bytes);

        return is_string($decoded) ? $decoded : $bytes;
    }

    private function relativeLuminance(int $r, int $g, int $b): float
    {
        $channel = static function (int $c): float {
            $s = $c / 255.0;

            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($r) + 0.7152 * $channel($g) + 0.0722 * $channel($b);
    }

    /**
     * @return array{float, float, float}
     */
    private function rgbToHsl(int $r, int $g, int $b): array
    {
        $rf = $r / 255.0;
        $gf = $g / 255.0;
        $bf = $b / 255.0;

        $max = max($rf, $gf, $bf);
        $min = min($rf, $gf, $bf);
        $l = ($max + $min) / 2.0;

        if ($max === $min) {
            return [0.0, 0.0, round($l, 4)];
        }

        $d = $max - $min;
        $s = $l > 0.5 ? $d / (2.0 - $max - $min) : $d / ($max + $min);

        $h = match ($max) {
            $rf => (($gf - $bf) / $d) + ($gf < $bf ? 6.0 : 0.0),
            $gf => (($bf - $rf) / $d) + 2.0,
            default => (($rf - $gf) / $d) + 4.0,
        };
        $h *= 60.0;

        return [round($h, 1), round($s, 4), round($l, 4)];
    }

    /**
     * @return array{float, float, float}
     */
    private function rgbToOklch(int $r, int $g, int $b): array
    {
        $lin = static function (int $c): float {
            $v = $c / 255.0;

            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        };

        $rl = $lin($r);
        $gl = $lin($g);
        $bl = $lin($b);

        $l = 0.4122214708 * $rl + 0.5363325363 * $gl + 0.0514459929 * $bl;
        $m = 0.2119034982 * $rl + 0.6806995451 * $gl + 0.1073969566 * $bl;
        $s = 0.0883024619 * $rl + 0.2817188376 * $gl + 0.6299787005 * $bl;

        $l_ = max(0.0, $l) ** (1.0 / 3.0);
        $m_ = max(0.0, $m) ** (1.0 / 3.0);
        $s_ = max(0.0, $s) ** (1.0 / 3.0);

        $okL = 0.2104542553 * $l_ + 0.7936177850 * $m_ - 0.0040720468 * $s_;
        $okA = 1.9779984951 * $l_ - 2.4285922050 * $m_ + 0.4505937099 * $s_;
        $okB = 0.0259040371 * $l_ + 0.7827717662 * $m_ - 0.8086757660 * $s_;

        $c = sqrt($okA * $okA + $okB * $okB);
        $h = rad2deg(atan2($okB, $okA));
        if ($h < 0) {
            $h += 360.0;
        }

        return [round($okL, 4), round($c, 4), round($h, 1)];
    }
}
