<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

/**
 * Validates that a generated page direction is a single self-contained
 * static HTML file (SPEC §10.2.4): inline CSS, no external scripts or
 * stylesheets except Google Fonts.
 */
final class HtmlDirectionValidator
{
    /**
     * @return list<string> validation error messages (empty = valid)
     */
    public function validate(string $html): array
    {
        $errors = [];

        if (trim($html) === '') {
            return ['Direction HTML is empty.'];
        }

        if (preg_match('/<html[\s>]/i', $html) !== 1 && preg_match('/<!DOCTYPE\s+html/i', $html) !== 1) {
            $errors[] = 'Direction must be a full HTML document (<html> element missing).';
        }

        if (preg_match('/<style[\s>]/i', $html) !== 1) {
            $errors[] = 'Direction must carry inline CSS in a <style> element.';
        }

        if (preg_match('/<script\b[^>]*>/i', $html) === 1) {
            $errors[] = 'Direction must not contain <script> elements; it must be static HTML with inline CSS only.';
        }

        // External references: anything http(s) or protocol-relative except Google Fonts.
        $withoutFonts = preg_replace('/https?:\/\/fonts\.googleapis\.com[^"\'\s)]*/i', '', $html) ?? $html;
        $withoutFonts = preg_replace('/https?:\/\/fonts\.gstatic\.com[^"\'\s)]*/i', '', $withoutFonts) ?? $withoutFonts;

        if (preg_match('/(?:href|src)\s*=\s*["\']\s*(?:https?:)?\/\//i', $withoutFonts) === 1) {
            $errors[] = 'Direction references external resources; only Google Fonts links are allowed.';
        }

        if (preg_match('/url\(\s*["\']?\s*(?:https?:)?\/\//i', $withoutFonts) === 1) {
            $errors[] = 'Direction CSS references external URLs; only Google Fonts are allowed.';
        }

        if (preg_match('/@import\s+(?:url\()?["\']?\s*(?!https?:\/\/fonts\.googleapis\.com)/i', $withoutFonts) === 1) {
            $errors[] = 'Direction CSS @import is only allowed for Google Fonts.';
        }

        if (stripos($html, 'lorem ipsum') !== false) {
            $errors[] = 'Direction must use real copy derived from the brief, not lorem ipsum.';
        }

        return $errors;
    }
}
