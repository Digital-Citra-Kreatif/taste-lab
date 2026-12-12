<?php

declare(strict_types=1);

namespace TasteLab\Curation\Services;

use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Storage;
use TasteLab\Ai\Config\AiProfile;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Support\AiCache;
use TasteLab\Ai\Tiers\TierClient;
use TasteLab\Curation\Exceptions\CurationException;

/**
 * Generates a neutral 60-120 word design description and one-line headline_summary
 * from fold + full screenshots on the cheap tier (SPEC §6.6 step 1).
 */
final class DescriptionService
{
    public function __construct(
        private readonly TierClient $tiers,
    ) {}

    public function describe(Design $design, ?DesignCapture $capture = null, bool $force = false): Design
    {
        $capture ??= $design->currentCapture;
        if (! $capture instanceof DesignCapture) {
            throw new CurationException("Design [{$design->id}] has no capture to describe.");
        }

        if (! $force && is_string($design->description) && trim($design->description) !== '' && is_string($design->headline_summary) && trim($design->headline_summary) !== '') {
            return $design;
        }

        // Ember-only mode is text-only: Meta Ember vision on real screenshots
        // times out (verified live: >300s even downscaled), so describe from
        // measured palette/font/structure facts instead of attaching images.
        $emberTextOnly = AiProfile::isEmberOnly();

        $images = $emberTextOnly ? [] : $this->resolveScreenshotInputs($capture);
        if (! $emberTextOnly && $images === []) {
            throw new CurationException("Design [{$design->id}] capture [{$capture->id}] has no screenshot files for description.");
        }

        $cacheModelKey = $this->configuredCheapModelKey().($emberTextOnly ? ':text-only' : '');

        $run = function () use ($capture, $design, $emberTextOnly, $images): array {
            $instructions = 'You describe website designs neutrally for an internal design reference library. Return ONLY valid JSON matching the schema.';
            $prompt = <<<'PROMPT'
Inspect the above-the-fold screenshot (first image) and the full-page screenshot (second image, if provided).
Write:
1. `headline_summary`: one concise neutral sentence (10-20 words) summarizing the layout and visual direction.
2. `description`: a 60-120 word neutral, factual description covering layout structure, typography, colour palette, imagery, mood, and notable visual details across the page.

STRICT RULES:
- NEVER mention the company, brand, product, or domain name (refer to "the brand" or "the product" if needed).
- NEVER use subjective praise or value words (such as "beautiful", "stunning", "sleek", "elegant", "modern", "impressive", "seamless", "amazing", "great"). Describe observable visual facts only.
PROMPT;

            if ($emberTextOnly) {
                $prompt = "No screenshots are attached. Write strictly from the measured facts below (palette, fonts, structure and motion measured from the page's pixels/HTML/CSS).\n\n"
                    .MeasurementService::factsSummary($capture)
                    ."\n\nWrite:\n"
                    ."1. `headline_summary`: one concise neutral sentence (10-20 words) summarizing the layout and visual direction implied by the measured facts.\n"
                    ."2. `description`: a 60-120 word neutral, factual description covering layout structure, typography, colour palette, imagery, mood, and notable visual details implied by the measured facts. Do not invent details the facts do not support.\n\n"
                    ."STRICT RULES:\n"
                    ."- NEVER mention the company, brand, product, or domain name (refer to \"the brand\" or \"the product\" if needed).\n"
                    ."- NEVER use subjective praise or value words (such as \"beautiful\", \"stunning\", \"sleek\", \"elegant\", \"modern\", \"impressive\", \"seamless\", \"amazing\", \"great\"). Describe observable measured facts only.\n";
            }

            $response = $this->tiers->runStructured(
                tier: 'cheap',
                task: 'describe',
                prompt: $prompt,
                schema: static fn (JsonSchema $schema): array => [
                    'headline_summary' => $schema->string()->required(),
                    'description' => $schema->string()->required(),
                ],
                instructions: $instructions,
                images: $images,
                validator: static function (array $data): array {
                    $errors = [];
                    $headline = trim((string) ($data['headline_summary'] ?? ''));
                    $desc = trim((string) ($data['description'] ?? ''));

                    if ($headline === '' || mb_strlen($headline) < 10) {
                        $errors[] = 'headline_summary must be a non-empty summary sentence.';
                    }
                    if ($desc === '' || str_word_count($desc) < 15) {
                        $errors[] = 'description must contain a factual multi-sentence description (aim for 60-120 words).';
                    }

                    return $errors;
                },
                related: $design,
                scope: AiCall::SCOPE_CURATION,
            );

            $structured = $response->structured ?? [];

            return [
                'headline_summary' => trim((string) ($structured['headline_summary'] ?? '')),
                'description' => trim((string) ($structured['description'] ?? '')),
                'model' => $response->model,
            ];
        };

        /** @var array{headline_summary: string, description: string, model: string} $result */
        $result = $force
            ? $run()
            : AiCache::rememberDescription($capture->id, $cacheModelKey, $run);

        $design->forceFill([
            'headline_summary' => $result['headline_summary'],
            'description' => $result['description'],
        ])->save();

        return $design;
    }

    /**
     * @return list<string>
     */
    private function resolveScreenshotInputs(DesignCapture $capture): array
    {
        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));
        $inputs = [];

        $foldPath = CaptureService::resolveFoldPngPath($capture);
        if ($foldPath !== null && is_file($foldPath)) {
            $inputs[] = $foldPath;
        }

        if ($capture->full_path !== null && $disk->exists($capture->full_path)) {
            $fullLocal = $disk->path($capture->full_path);
            if ($fullLocal !== $foldPath && is_file($fullLocal)) {
                $inputs[] = $fullLocal;
            }
        }

        return $inputs;
    }

    private function configuredCheapModelKey(): string
    {
        $provider = (string) config('taste.tiers.cheap.provider', 'meta');
        $model = (string) config('taste.tiers.cheap.model', 'muse-ember-1.1');

        return "{$provider}:{$model}";
    }
}
