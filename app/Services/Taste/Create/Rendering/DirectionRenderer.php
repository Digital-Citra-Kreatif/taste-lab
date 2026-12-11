<?php

declare(strict_types=1);

namespace App\Services\Taste\Create\Rendering;

/**
 * Renders a generated HTML direction to screenshots at the capture
 * viewports (SPEC §10.2.6): fold 1440x900, full 1440 wide, mobile 390x844.
 */
interface DirectionRenderer
{
    /**
     * @param  string  $htmlPath  absolute path to the direction HTML file
     * @param  string  $outputDirectory  absolute directory for screenshots
     * @return array{fold: string, full: string, mobile: string} absolute paths
     */
    public function render(string $htmlPath, string $outputDirectory): array;
}
