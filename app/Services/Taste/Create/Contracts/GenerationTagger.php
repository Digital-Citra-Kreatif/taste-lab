<?php

declare(strict_types=1);

namespace App\Services\Taste\Create\Contracts;

use App\Models\Taste\Generation;
use TasteLab\PreferenceEngine\Feature\FeatureVector;

/**
 * Tags a rendered direction screenshot into a preference feature vector
 * (SPEC §10.4: "features from tagging the rendered screenshot").
 */
interface GenerationTagger
{
    public function tag(Generation $generation, string $foldPngPath): ?FeatureVector;
}
