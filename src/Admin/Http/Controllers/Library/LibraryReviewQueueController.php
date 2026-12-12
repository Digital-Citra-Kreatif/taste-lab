<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers\Library;

use App\Enums\Taste\DesignStatus;
use App\Models\Taste\Design;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use TasteLab\Library\Services\EmbeddingMatrixService;
use TasteLab\Library\Services\TaxonomyQueryService;
use TasteLab\Library\Support\DesignPresenter;

/**
 * Keyboard-driven quality-gate review queue for designs in `review` status (SPEC §6.7, §6.9).
 */
final class LibraryReviewQueueController
{
    public function index(
        Request $request,
        TaxonomyQueryService $taxonomy,
        EmbeddingMatrixService $matrix,
    ): Response {
        $version = $taxonomy->currentVersion();
        $taxonomyAttributes = $taxonomy->attributesForVersion($version);

        $optionLabels = [];
        foreach ($taxonomyAttributes as $attr) {
            if (is_array($attr->options)) {
                $optionLabels[$attr->key] = $attr->options;
            }
        }

        $totalInQueue = Design::query()->inReview()->count();

        $queue = Design::query()
            ->inReview()
            ->with([
                'source',
                'currentCapture',
                'attributes' => static function ($rel) use ($version): void {
                    $rel->where('taxonomy_version', $version)
                        ->whereIn('attribute_key', ['visual_style', 'layout', 'color_mode', 'density', 'industry']);
                },
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(100)
            ->get();

        $requestedId = (string) $request->string('design');
        /** @var Design|null $active */
        $active = $requestedId !== ''
            ? ($queue->firstWhere('id', $requestedId) ?? Design::query()->inReview()->with(['source', 'currentCapture'])->find($requestedId))
            : $queue->first();

        $activePayload = null;
        if ($active !== null) {
            $active->loadMissing([
                'source',
                'currentCapture',
                'attributes' => static fn ($q) => $q->where('taxonomy_version', $version),
            ]);

            $effective = $taxonomy->resolveEffectiveAttributes($active, $taxonomyAttributes, $version);
            $similar = array_map(
                static fn (array $item): array => [
                    'id' => $item['design']->id,
                    'site_name' => $item['design']->site_name ?? $item['design']->url,
                    'url' => $item['design']->url,
                    'status' => $item['design']->status->value,
                    'similarity' => $item['similarity'],
                    'similarity_kind' => $item['similarity_kind'],
                    'thumb_url' => DesignPresenter::captureUrl($item['design']->currentCapture?->id, 'thumb'),
                ],
                $matrix->similarTo($active, 6),
            );

            $activePayload = [
                ...DesignPresenter::toCard($active, $version, $optionLabels),
                'description' => $active->description,
                'notes' => $active->notes,
                'full_truncated' => $active->currentCapture !== null ? $active->currentCapture->full_truncated : false,
                'attributes' => array_values(array_filter(
                    $effective,
                    static fn (array $a): bool => ($a['core'] ?? false) === true && $a['effective_value'] !== null,
                )),
                'similar_designs' => $similar,
            ];
        }

        return Inertia::render('Taste/Library/ReviewQueue', [
            'totalCount' => $totalInQueue,
            'queue' => $queue->map(
                static fn (Design $d): array => DesignPresenter::toCard($d, $version, $optionLabels),
            )->values()->all(),
            'activeDesign' => $activePayload,
            'qualityThresholds' => config('taste.curation.quality_thresholds'),
        ]);
    }

    public function decide(Request $request, Design $design): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['approve', 'reject', 'duplicate'])],
            'duplicate_of_id' => ['nullable', 'string', Rule::exists('taste_designs', 'id')],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $action = (string) $validated['action'];
        $duplicateOfId = $validated['duplicate_of_id'] ?? null;

        if ($action === 'duplicate') {
            if ($duplicateOfId === null || $duplicateOfId === '') {
                throw ValidationException::withMessages([
                    'duplicate_of_id' => 'Select the original design before marking as duplicate.',
                ]);
            }

            if ($duplicateOfId === $design->id) {
                throw ValidationException::withMessages([
                    'duplicate_of_id' => 'A design cannot be a duplicate of itself.',
                ]);
            }
        }

        $newStatus = match ($action) {
            'approve' => DesignStatus::Published,
            'reject' => DesignStatus::Rejected,
            default => DesignStatus::Duplicate,
        };

        $design->update([
            'status' => $newStatus,
            'duplicate_of_id' => $action === 'duplicate' ? $duplicateOfId : null,
            'notes' => array_key_exists('notes', $validated) && $validated['notes'] !== null
                ? $validated['notes']
                : $design->notes,
        ]);

        $label = match ($action) {
            'approve' => 'approved and published',
            'reject' => 'rejected',
            default => 'marked as duplicate',
        };

        return redirect()
            ->route('sunrice.admin.taste.library.review-queue')
            ->with('success', "{$design->site_name} {$label}.");
    }
}
