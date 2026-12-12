<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Validates that a generated page direction is a single self-contained
 * static HTML file (SPEC §10.2.4): inline CSS, no scripts, event handlers,
 * nested documents, or remote resource loads. Only local relative assets
 * and inline raster data URIs may be loaded.
 *
 * Parsing uses DOMDocument with libxml network access disabled; every
 * element must be on the static allowlist and every URL-bearing attribute
 * is classified explicitly instead of relying on substring patterns.
 */
final class HtmlDirectionValidator
{
    /** @var array<string, true> */
    private const array ALLOWED_TAGS = [
        'html' => true, 'head' => true, 'body' => true, 'title' => true,
        'meta' => true, 'style' => true,
        'header' => true, 'footer' => true, 'main' => true, 'nav' => true,
        'section' => true, 'article' => true, 'aside' => true, 'div' => true,
        'span' => true, 'p' => true, 'address' => true,
        'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true, 'h5' => true, 'h6' => true,
        'ul' => true, 'ol' => true, 'li' => true, 'dl' => true, 'dt' => true, 'dd' => true,
        'a' => true, 'img' => true, 'picture' => true, 'source' => true,
        'video' => true, 'audio' => true, 'track' => true,
        'figure' => true, 'figcaption' => true, 'blockquote' => true, 'q' => true, 'cite' => true,
        'em' => true, 'strong' => true, 'small' => true, 'mark' => true, 'abbr' => true,
        'time' => true, 'data' => true, 'code' => true, 'pre' => true, 'kbd' => true,
        'samp' => true, 'var' => true, 'sub' => true, 'sup' => true, 'i' => true, 'b' => true,
        'u' => true, 's' => true, 'br' => true, 'hr' => true, 'wbr' => true,
        'details' => true, 'summary' => true, 'button' => true,
        'table' => true, 'caption' => true, 'colgroup' => true, 'col' => true,
        'thead' => true, 'tbody' => true, 'tfoot' => true, 'tr' => true, 'td' => true, 'th' => true,
        // Inline SVG artwork (no animation, scripting, or foreign content).
        'svg' => true, 'path' => true, 'circle' => true, 'ellipse' => true, 'rect' => true,
        'line' => true, 'polyline' => true, 'polygon' => true, 'g' => true, 'defs' => true,
        'use' => true, 'symbol' => true, 'text' => true, 'tspan' => true, 'textpath' => true,
        'image' => true, 'lineargradient' => true, 'radialgradient' => true, 'stop' => true,
        'clippath' => true, 'mask' => true, 'pattern' => true,
    ];

    /** @var array<string, true> Resource-loading attributes checked per element. */
    private const array RESOURCE_ATTRIBUTES = [
        'src' => true, 'poster' => true, 'data' => true, 'background' => true,
        'dynsrc' => true, 'lowsrc' => true, 'longdesc' => true,
    ];

    /**
     * @return list<string> validation error messages (empty = valid)
     */
    public function validate(string $html): array
    {
        $errors = [];

        if (trim($html) === '') {
            return ['Direction HTML is empty.'];
        }

        $maxBytes = (int) config('taste.create.render.max_html_bytes', 2000000);

        if ($maxBytes > 0 && strlen($html) > $maxBytes) {
            $errors[] = sprintf('Direction HTML exceeds the %d byte limit.', $maxBytes);
        }

        if (stripos($html, 'lorem ipsum') !== false) {
            $errors[] = 'Direction must use real copy derived from the brief, not lorem ipsum.';
        }

        $document = $this->parse($html);

        if ($document === null || ! $document->documentElement instanceof DOMElement) {
            $errors[] = 'Direction must be a full HTML document (<html> element missing).';

            return $errors;
        }

        if (strtolower($document->documentElement->nodeName) !== 'html') {
            $errors[] = 'Direction must be a full HTML document (<html> element missing).';
        }

        $styleCount = 0;
        $this->walk($document, function (DOMElement $element) use (&$errors, &$styleCount): void {
            $tag = strtolower($element->nodeName);

            // Strip any namespace prefix libxml preserved (e.g. svg:path).
            if (str_contains($tag, ':')) {
                $tag = substr($tag, strrpos($tag, ':') + 1);
            }

            if ($tag === 'style') {
                $styleCount++;
            }

            if (! isset(self::ALLOWED_TAGS[$tag])) {
                $errors[] = sprintf('Direction contains disallowed <%s> element; only static markup is allowed.', $tag);

                return;
            }

            if ($tag === 'meta' && $element->hasAttribute('http-equiv')) {
                $errors[] = 'Direction contains a disallowed <meta http-equiv> element; refresh and pivot directives are not allowed.';
            }

            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->nodeName);
                $value = $attribute->nodeValue ?? '';

                if (str_starts_with($name, 'on')) {
                    $errors[] = sprintf('Direction <%s> has a disallowed event handler attribute [%s].', $tag, $name);

                    continue;
                }

                if (in_array($name, ['srcdoc', 'formaction', 'action', 'ping', 'manifest'], true)) {
                    $errors[] = sprintf('Direction <%s> has a disallowed [%s] attribute.', $tag, $name);

                    continue;
                }

                if ($name === 'style') {
                    foreach ($this->validateCss($value, sprintf('Direction <%s> style attribute', $tag)) as $cssError) {
                        $errors[] = $cssError;
                    }

                    continue;
                }

                if ($this->isResourceAttribute($tag, $name)) {
                    if ($name === 'srcset') {
                        foreach ($this->validateSrcset($value, $tag) as $srcsetError) {
                            $errors[] = $srcsetError;
                        }
                    } elseif (! $this->isAllowedResourceUrl($value) || $this->hasDangerousScheme($value)) {
                        $errors[] = sprintf('Direction <%s> [%s] must reference a local asset or inline raster data URI only.', $tag, $name);
                    }

                    continue;
                }

                if ($this->isHrefAttribute($tag, $name)) {
                    if ($tag === 'use') {
                        if (! $this->isFragmentUrl($value)) {
                            $errors[] = 'Direction <use> href must reference a local fragment only.';
                        }
                    } elseif ($tag === 'image' && str_ends_with($tag, 'image')) {
                        if (! $this->isAllowedResourceUrl($value) || $this->hasDangerousScheme($value)) {
                            $errors[] = sprintf('Direction <%s> [%s] must reference a local asset or inline raster data URI only.', $tag, $name);
                        }
                    } elseif (! $this->isAllowedNavigationUrl($value)) {
                        $errors[] = sprintf('Direction <%s> [%s] uses a disallowed URL scheme or value.', $tag, $name);
                    }

                    continue;
                }

                if ($this->hasDangerousScheme($value) && in_array($name, ['href', 'src', 'xlink:href', 'cite', 'data', 'poster', 'background'], true)) {
                    $errors[] = sprintf('Direction <%s> [%s] uses a disallowed URL scheme or value.', $tag, $name);
                }
            }

            if ($tag === 'style') {
                foreach ($this->validateCss($element->textContent, 'Direction CSS') as $cssError) {
                    $errors[] = $cssError;
                }
            }
        });

        if ($styleCount === 0) {
            $errors[] = 'Direction must carry inline CSS in a <style> element.';
        }

        return array_values(array_unique($errors));
    }

    private function parse(string $html): ?DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new DOMDocument;
            $loaded = $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);

            return $loaded === false ? null : $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function walk(DOMNode $node, callable $visit): void
    {
        if ($node instanceof DOMElement) {
            $visit($node);
        }

        foreach ($node->childNodes ?? [] as $child) {
            $this->walk($child, $visit);
        }
    }

    private function isResourceAttribute(string $tag, string $name): bool
    {
        if ($name === 'srcset') {
            return in_array($tag, ['img', 'source'], true);
        }

        if (! isset(self::RESOURCE_ATTRIBUTES[$name])) {
            return false;
        }

        return match ($tag) {
            'img', 'source', 'video', 'audio', 'track' => $name === 'src' || $name === 'poster',
            default => false,
        };
    }

    private function isHrefAttribute(string $tag, string $name): bool
    {
        if ($name === 'href') {
            return in_array($tag, ['a', 'use', 'image'], true);
        }

        return $name === 'xlink:href' && in_array($tag, ['a', 'use', 'image'], true);
    }

    private function isFragmentUrl(string $value): bool
    {
        $trimmed = trim($value);

        return str_starts_with($trimmed, '#') && strlen($trimmed) > 1;
    }

    private function isAllowedResourceUrl(string $value): bool
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return false;
        }

        if ($this->isFragmentUrl($trimmed)) {
            return true;
        }

        if ($this->isInlineRasterDataUri($trimmed)) {
            return true;
        }

        return $this->isLocalRelativeUrl($trimmed);
    }

    private function isAllowedNavigationUrl(string $value): bool
    {
        $trimmed = trim($value);

        if ($trimmed === '' || $this->hasDangerousScheme($trimmed)) {
            return false;
        }

        if ($this->isFragmentUrl($trimmed) || $this->isLocalRelativeUrl($trimmed)) {
            return true;
        }

        return preg_match('#^(?:https?|mailto|tel):#i', $trimmed) === 1;
    }

    private function isLocalRelativeUrl(string $value): bool
    {
        if ($value === '' || str_starts_with($value, '/') || str_starts_with($value, '\\') || str_contains($value, '\\')) {
            return false;
        }

        // Reject any scheme (http:, file:, data:, javascript:, ...) and
        // protocol-relative references, which the checks above miss for
        // values such as "java script:" once controls are stripped.
        $compact = preg_replace('/[\x00-\x20\x7F]/', '', $value) ?? $value;

        if (str_starts_with($compact, '//') || preg_match('#^[a-z][a-z0-9+.\-]*:#i', $compact) === 1) {
            return false;
        }

        $path = preg_replace('/[?#].*$/s', '', $value) ?? $value;

        foreach (explode('/', $path) as $segment) {
            $decoded = strtolower(rawurldecode($segment));

            if ($decoded === '..') {
                return false;
            }
        }

        return true;
    }

    private function isInlineRasterDataUri(string $value): bool
    {
        return preg_match('#^data:(?:image/(?:png|jpeg|gif|webp)|audio/[a-z0-9.+-]+|video/[a-z0-9.+-]+);base64,[a-z0-9+/=\s]+$#i', $value) === 1;
    }

    private function hasDangerousScheme(string $value): bool
    {
        $compact = preg_replace('/[\x00-\x20\x7F]/', '', trim($value)) ?? $value;

        if (preg_match('#^(?:javascript|vbscript|file|blob|data\s*:\s*(?:text/html|image/svg\+xml))#i', $compact) === 1) {
            return true;
        }

        // Any data: URI that is not an allowed raster/media payload is
        // treated as dangerous for resource and navigation contexts;
        // callers check allowed data URIs before consulting this.
        return false;
    }

    /**
     * @return list<string>
     */
    private function validateSrcset(string $value, string $tag): array
    {
        $errors = [];
        $trimmed = trim($value);

        if ($trimmed === '') {
            return [sprintf('Direction <%s> [srcset] must not be empty.', $tag)];
        }

        if (stripos($trimmed, 'data:') !== false) {
            return [sprintf('Direction <%s> [srcset] must not use data URIs; use src for inline data.', $tag)];
        }

        foreach (explode(',', $trimmed) as $candidate) {
            $candidate = trim($candidate);

            if ($candidate === '') {
                continue;
            }

            $url = preg_split('/\s+/', $candidate)[0] ?? '';

            if (! $this->isAllowedResourceUrl($url) || $this->hasDangerousScheme($url)) {
                $errors[] = sprintf('Direction <%s> [srcset] must reference local assets only.', $tag);
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function validateCss(string $css, string $context): array
    {
        $errors = [];

        if (preg_match('/@import\b/i', $css) === 1) {
            $errors[] = $context.' must not use @import; external CSS loads are not allowed.';
        }

        if (preg_match('/\bexpression\s*\(/i', $css) === 1
            || preg_match('/(?:javascript|vbscript)\s*:/i', $css) === 1
            || preg_match('/\bbehavior\s*:|-moz-binding/i', $css) === 1) {
            $errors[] = $context.' contains disallowed script-capable CSS.';
        }

        if (preg_match_all('/url\(\s*([\'"]?)(.*?)\1\s*\)/is', $css, $matches) > 0) {
            foreach ($matches[2] as $rawUrl) {
                $url = trim((string) $rawUrl);

                if (! $this->isAllowedResourceUrl($url) || $this->hasDangerousScheme($url)) {
                    // Inline SVG paint servers reference local fragments,
                    // which isAllowedResourceUrl already accepts.
                    $errors[] = $context.' references a disallowed URL; only local assets, fragments, and inline raster data are allowed.';
                }
            }
        }

        return $errors;
    }
}
