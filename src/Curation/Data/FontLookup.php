<?php

declare(strict_types=1);

namespace TasteLab\Curation\Data;

/**
 * Bundled lookup table (~2,100+ Google Fonts + common foundry/system families)
 * mapping font family names to serif / sans / mono / display (SPEC §6.5).
 */
final class FontLookup
{
    /** @var array<string, string>|null */
    private ?array $map = null;

    /** @var array<string, string> */
    private const array GENERIC_FAMILIES = [
        'serif' => 'serif',
        'sans-serif' => 'sans',
        'sans' => 'sans',
        'monospace' => 'mono',
        'mono' => 'mono',
        'ui-sans-serif' => 'sans',
        'ui-serif' => 'serif',
        'ui-monospace' => 'mono',
        'ui-rounded' => 'sans',
        'system-ui' => 'sans',
        '-apple-system' => 'sans',
        'blinkmacsystemfont' => 'sans',
        'cursive' => 'display',
        'fantasy' => 'display',
    ];

    /** @var list<string> */
    private const array IGNORED_TOKENS = [
        'inherit',
        'initial',
        'unset',
        'revert',
        'revert-layer',
        'none',
        'normal',
        'auto',
        'emoji',
        'apple color emoji',
        'segoe ui emoji',
        'segoe ui symbol',
        'noto color emoji',
        'font awesome',
        'fontawesome',
        'font awesome 5 free',
        'font awesome 5 brands',
        'font awesome 6 free',
        'font awesome 6 brands',
        'material icons',
        'material symbols outlined',
        'material symbols rounded',
        'icomoon',
        'glyphicons',
        'dashicons',
        'swiper-icons',
        'slick',
        'lucide',
        'star',
        'woocommerce',
        'eicons',
        'etmodules',
        'revicons',
        'flexslider-icon',
        'themify',
        'eleganticons',
        'ionicons',
        'feather',
        'simple-line-icons',
    ];

    public function classify(string $family): ?string
    {
        $normalized = self::normalizeName($family);
        if ($normalized === null) {
            return null;
        }

        if (isset(self::GENERIC_FAMILIES[$normalized])) {
            return self::GENERIC_FAMILIES[$normalized];
        }

        $map = $this->all();

        if (isset($map[$normalized])) {
            return $map[$normalized];
        }

        // Try stripping variable / weight / optical-size suffixes (e.g. "Sohne-Var", "Inter Variable")
        $stripped = $this->stripVariantSuffixes($normalized);
        if ($stripped !== $normalized && isset($map[$stripped])) {
            return $map[$stripped];
        }

        // Try replacing hyphens with spaces (e.g. "neue-haas-grotesk" -> "neue haas grotesk")
        $spaced = trim((string) preg_replace('/[-_]+/', ' ', $stripped));
        if ($spaced !== '' && isset($map[$spaced])) {
            return $map[$spaced];
        }

        return null;
    }

    public static function isGenericOrIgnored(string $family): bool
    {
        $normalized = self::normalizeName($family);
        if ($normalized === null) {
            return true;
        }

        return isset(self::GENERIC_FAMILIES[$normalized]);
    }

    public static function normalizeName(string $family): ?string
    {
        $decoded = html_entity_decode($family, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Strip truncated HTML entities like "&quot" or "&#8211" at CSS boundaries
        $decoded = preg_replace('/&(?:quot|apos|amp|lt|gt|nbsp|#\d+);?/i', '', $decoded) ?? $decoded;
        $clean = trim($decoded, " \t\n\r\0\x0B\"'");
        if ($clean === '' || str_starts_with($clean, 'var(') || str_contains($clean, '{')) {
            return null;
        }

        // Next.js generated font names like __Inter_e8ce0c or __Plus_Jakarta_Sans_123abc
        if (preg_match('/^__([A-Za-z0-9_]+)_[a-f0-9]{4,12}$/i', $clean, $matches) === 1) {
            $clean = str_replace('_', ' ', $matches[1]);
        }

        $clean = preg_replace('/\s+Fallback$/i', '', $clean) ?? $clean;
        // Strip en-dash / em-dash weight descriptors (e.g. "Crimson Text – Semi Bold")
        $clean = preg_replace('/\s*[–—]\s*(?:ultra\s*light|extra\s*light|semi\s*bold|extra\s*bold|regular|medium|bold|light|thin|black|heavy|italic).*$/iu', '', $clean) ?? $clean;
        $clean = strtolower(trim((string) preg_replace('/\s+/', ' ', $clean)));

        if ($clean === '' || in_array($clean, self::IGNORED_TOKENS, true)) {
            return null;
        }

        foreach (self::IGNORED_TOKENS as $ignored) {
            if (str_contains($clean, $ignored) && str_contains($ignored, 'awesome')) {
                return null;
            }
        }

        return $clean;
    }

    public static function canonicalBaseName(string $family): ?string
    {
        $normalized = self::normalizeName($family);
        if ($normalized === null) {
            return null;
        }

        $stripped = preg_replace(
            '/(?:[-\s_]+(?:variable|var|vf|regular|medium|bold|semibold|light|thin|black|heavy|italic|display|text|headline|body|web|pro|std|lt|mt))+$/i',
            '',
            $normalized,
        ) ?? $normalized;

        $stripped = trim($stripped, ' -_');

        return $stripped !== '' ? $stripped : $normalized;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }

        $path = base_path('resources/data/font-families.json');
        if (! is_file($path)) {
            return $this->map = [];
        }

        $contents = file_get_contents($path);
        $decoded = is_string($contents) ? json_decode($contents, true) : null;

        if (! is_array($decoded)) {
            return $this->map = [];
        }

        $normalized = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $normalized[strtolower($k)] = $v;
            }
        }

        return $this->map = $normalized;
    }

    private function stripVariantSuffixes(string $name): string
    {
        $result = preg_replace(
            '/(?:[-\s_]+(?:variable|var|vf|regular|medium|bold|semibold|light|thin|black|heavy|italic|display|text|headline|body|web|pro|std|lt|mt))+$/i',
            '',
            $name,
        ) ?? $name;

        return trim($result, ' -_');
    }
}
