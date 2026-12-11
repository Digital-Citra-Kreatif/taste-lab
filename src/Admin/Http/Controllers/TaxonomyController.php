<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use App\Models\Taste\TaxonomyAttribute;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use TasteLab\Library\Services\TaxonomyQueryService;

/**
 * Read-only view of the versioned design taxonomy (SPEC §6.3, §13).
 * Editing options and triggering library re-tagging lands in W6.
 */
final class TaxonomyController
{
    public function index(Request $request, TaxonomyQueryService $taxonomy): Response
    {
        $availableVersions = $taxonomy->availableVersions();
        $currentVersion = $taxonomy->currentVersion();
        $requestedVersion = $request->integer('version', $currentVersion);
        $activeVersion = in_array($requestedVersion, $availableVersions, true)
            ? $requestedVersion
            : $currentVersion;

        $attributes = $taxonomy->attributesForVersion($activeVersion)
            ->map(static fn (TaxonomyAttribute $attr): array => [
                'id' => $attr->id,
                'key' => $attr->key,
                'version' => $attr->version,
                'group' => $attr->group,
                'kind' => $attr->kind->value,
                'label' => $attr->label,
                'options' => $attr->options,
                'scale' => $attr->scale,
                'jev_instructions' => $attr->jev_instructions,
                'jev_criteria' => $attr->jev_criteria,
                'in_preference_model' => $attr->in_preference_model,
                'core' => $attr->core,
                'sort' => $attr->sort,
            ])
            ->values()
            ->all();

        return Inertia::render('Taste/Taxonomy/Index', [
            'currentVersion' => $currentVersion,
            'activeVersion' => $activeVersion,
            'availableVersions' => $availableVersions,
            'attributes' => $attributes,
        ]);
    }
}
