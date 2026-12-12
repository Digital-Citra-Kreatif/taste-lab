<?php

declare(strict_types=1);

namespace TasteLab\Curation\Exceptions;

/**
 * Thrown before a capture when remaining Firecrawl credits are at or below
 * the configured floor. This is a run-level stop condition, not a per-design
 * capture failure: the design must not be marked capture-failed.
 */
final class InsufficientFirecrawlCreditsException extends CurationException {}
