<?php

declare(strict_types=1);

namespace TasteLab\Curation\Exceptions;

/**
 * Thrown before a capture when the published-design cap has been reached.
 * This is a run-level stop condition, not a per-design capture failure:
 * the design must not be marked capture-failed.
 */
final class PublishedCapReachedException extends CurationException {}
