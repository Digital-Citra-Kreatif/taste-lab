<?php

declare(strict_types=1);

namespace App\Services\Taste\Profile;

use App\Enums\Taste\ProfileStatus;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Swipe;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use TasteLab\Ai\Models\AiCall;
use TasteLab\Ai\Tiers\TierClient;

/**
 * Generates and regenerates grounded Taste Profiles using the `profile` AI tier (SPEC §9.1, §9.3).
 */
final readonly class ProfileWriterService
{
    public function __construct(
        private ProfileWriterInputAssembler $assembler,
        private ProfileGroundingChecker $grounding,
        private TierClient $tiers,
    ) {}

    /**
     * Generate and store a new draft Profile version for a concluded evaluation session.
     * Carries forward overrides, pins, exclusions, and notes from the latest profile of the same session
     * so "Refine with more swipes" preserves manual adjustments (SPEC §9.3).
     */
    public function generateForSession(EvaluationSession $session): Profile
    {
        $session->loadMissing('project');

        $previousForSession = Profile::query()
            ->where('project_id', $session->project_id)
            ->where('session_id', $session->id)
            ->orderByDesc('version')
            ->first();

        $overrides = is_array($previousForSession?->overrides) ? $previousForSession->overrides : [];
        $pinnedIds = is_array($previousForSession?->pinned_design_ids) ? $previousForSession->pinned_design_ids : [];
        $excludedIds = is_array($previousForSession?->excluded_design_ids) ? $previousForSession->excluded_design_ids : [];
        $notes = $previousForSession?->notes;
        $claimReviews = is_array($previousForSession?->claim_reviews) ? $previousForSession->claim_reviews : [];

        $revisionAtAssemble = (int) ($session->evidence_revision ?? 0);
        $input = $this->assembler->assemble($session, $overrides, $pinnedIds, $excludedIds);

        $profileId = (string) Str::ulid();
        $placeholder = new Profile;
        $placeholder->id = $profileId;

        $groundedOutput = $this->callWriterModel($input, $placeholder);

        // Version the evidence this draft was built from. If a comment
        // landed (or is still pending parse) while the writer ran, the
        // draft is visibly stale instead of silently missing it; the
        // comment job rebuilds it once parsing reconciles.
        $freshRevision = (int) (EvaluationSession::query()->whereKey($session->id)->value('evidence_revision') ?? $revisionAtAssemble);
        $draftStale = $freshRevision !== $revisionAtAssemble || $this->pendingCommentCount($session->id) > 0;

        return DB::transaction(function () use ($profileId, $session, $input, $overrides, $pinnedIds, $excludedIds, $notes, $claimReviews, $groundedOutput, $draftStale, $revisionAtAssemble): Profile {
            $nextVersion = ((int) Profile::query()
                ->where('project_id', $session->project_id)
                ->lockForUpdate()
                ->max('version')) + 1;

            $profile = new Profile([
                'project_id' => $session->project_id,
                'session_id' => $session->id,
                'version' => $nextVersion,
                'status' => ProfileStatus::Draft,
                'export' => $input->profileData->toArray(),
                'writer_output' => $groundedOutput,
                'narrative_md' => is_string($groundedOutput['narrative_md'] ?? null)
                    ? $groundedOutput['narrative_md']
                    : '',
                'narrative_edited' => false,
                'overrides' => $overrides,
                'effective_weights' => $input->effectiveProfile->effectiveWeights,
                'evidence_revision' => $revisionAtAssemble,
                'draft_stale' => $draftStale,
                'claim_reviews' => $claimReviews,
                'pinned_design_ids' => $pinnedIds,
                'excluded_design_ids' => $excludedIds,
                'notes' => $notes,
            ]);
            $profile->id = $profileId;
            $profile->save();

            $freshSession = EvaluationSession::query()->whereKey($session->id)->first();
            if ($freshSession !== null) {
                $sessionFlags = is_array($freshSession->flags) ? $freshSession->flags : [];
                $sessionFlags['first_draft_at'] ??= $profile->created_at?->toIso8601String() ?? now()->toIso8601String();
                $freshSession->flags = $sessionFlags;
                $freshSession->save();
            }

            return $profile;
        });
    }

    /**
     * Re-run the profile writer on an existing draft profile using its current effective profile (SPEC §9.3).
     */
    public function regenerateForProfile(Profile $profile, bool $replaceNarrative = true): Profile
    {
        $session = $profile->session()->with('project')->firstOrFail();

        $overrides = is_array($profile->overrides) ? $profile->overrides : [];
        $pinnedIds = is_array($profile->pinned_design_ids) ? $profile->pinned_design_ids : [];
        $excludedIds = is_array($profile->excluded_design_ids) ? $profile->excluded_design_ids : [];

        $input = $this->assembler->assemble($session, $overrides, $pinnedIds, $excludedIds);
        $groundedOutput = $this->callWriterModel($input, $profile);

        $profile->export = $input->profileData->toArray();
        $profile->effective_weights = $input->effectiveProfile->effectiveWeights;
        $profile->writer_output = $groundedOutput;

        if ($replaceNarrative || ! $profile->narrative_edited) {
            $profile->narrative_md = is_string($groundedOutput['narrative_md'] ?? null)
                ? $groundedOutput['narrative_md']
                : '';
            $profile->narrative_edited = false;
        }

        $profile->evidence_revision = (int) ($session->fresh()->evidence_revision ?? $profile->evidence_revision ?? 0);
        $profile->draft_stale = $this->pendingCommentCount($session->id) > 0;

        $profile->save();

        return $profile;
    }

    /**
     * Recompute and persist `export` and `effective_weights` for a profile without calling the AI writer.
     */
    public function syncEffectiveState(Profile $profile): Profile
    {
        $session = $profile->session()->firstOrFail();

        $input = $this->assembler->assemble(
            session: $session,
            rawOverrides: is_array($profile->overrides) ? $profile->overrides : [],
            pinnedDesignIds: is_array($profile->pinned_design_ids) ? $profile->pinned_design_ids : [],
            excludedDesignIds: is_array($profile->excluded_design_ids) ? $profile->excluded_design_ids : [],
        );

        $profile->export = $input->profileData->toArray();
        $profile->effective_weights = $input->effectiveProfile->effectiveWeights;
        $profile->evidence_revision = (int) ($session->evidence_revision ?? 0);
        $profile->draft_stale = $this->pendingCommentCount($session->id) > 0;
        $profile->save();

        return $profile;
    }

    /**
     * Comments recorded but not yet parsed: a draft written while any
     * of these are pending may be missing profile evidence.
     */
    public function pendingCommentCount(string $sessionId): int
    {
        return Swipe::query()
            ->where('session_id', $sessionId)
            ->swipeKind()
            ->notUndone()
            ->whereNotNull('comment')
            ->where('comment', '!=', '')
            ->whereNull('parsed_signals')
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function callWriterModel(ProfileWriterInput $input, Model $related): array
    {
        $prompt = $this->buildPrompt($input);

        $response = $this->tiers->runStructured(
            tier: 'profile',
            task: 'profile_write',
            prompt: $prompt,
            schema: $this->outputSchema(),
            instructions: $this->systemInstructions(),
            images: $input->images,
            validator: function (array $structured) use ($input): array {
                $evaluation = $this->grounding->evaluate(
                    output: $structured,
                    exporter: $input->profileData,
                    sessionVerdictByDesignId: $input->sessionVerdictByDesignId,
                );

                if ($evaluation->exceedsThreshold(ProfileGroundingChecker::MAX_DROP_RATIO)) {
                    return [
                        sprintf(
                            'Grounding validation failed: %.0f%% (%d of %d) trait items violated grounding rules (max allowed 20%%): %s',
                            $evaluation->dropRatio * 100,
                            $evaluation->droppedPolarCount ?: $evaluation->droppedAllCount,
                            $evaluation->checkedPolarCount ?: $evaluation->checkedAllCount,
                            implode(' | ', $evaluation->failures),
                        ),
                    ];
                }

                return [];
            },
            related: $related,
            projectId: $input->project->id,
            scope: AiCall::SCOPE_EVALUATION,
        );

        /** @var array<string, mixed> $structured */
        $structured = $response->structured ?? [];

        $applied = $this->grounding->applyAndLog(
            output: $structured,
            exporter: $input->profileData,
            sessionVerdictByDesignId: $input->sessionVerdictByDesignId,
            sessionId: $input->session->id,
        );

        return $applied->cleanedOutput;
    }

    /**
     * @return \Closure(JsonSchema): array<string, Type>
     */
    private function outputSchema(): \Closure
    {
        return static function (JsonSchema $schema): array {
            $polarItem = $schema->object([
                'attribute' => $schema->string()->required(),
                'value' => $schema->string()->required(),
                'strength' => $schema->number()->min(0)->max(1)->required(),
                'confidence' => $schema->number()->min(0)->max(1)->required(),
                'why' => $schema->string()->required(),
                'evidence' => $schema->array()->items($schema->string())->required(),
            ]);

            $noteItem = $schema->object([
                'attribute' => $schema->string()->required(),
                'note' => $schema->string()->required(),
            ]);

            return [
                'summary' => $schema->string()->required(),
                'directions' => $schema->array()->items(
                    $schema->object([
                        'name' => $schema->string()->required(),
                        'share' => $schema->number()->min(0)->max(1)->required(),
                    ]),
                )->min(1)->required(),
                'likes' => $schema->array()->items($polarItem)->required(),
                'dislikes' => $schema->array()->items($polarItem)->required(),
                'neutral' => $schema->array()->items($noteItem)->required(),
                'unclear' => $schema->array()->items($noteItem)->required(),
                'tensions' => $schema->array()->items($schema->string())->required(),
                'tokens_direction' => $schema->object([
                    'type' => $schema->string()->required(),
                    'palette' => $schema->string()->required(),
                    'spacing' => $schema->string()->required(),
                    'radius' => $schema->string()->required(),
                    'imagery' => $schema->string()->required(),
                ])->required(),
                'do' => $schema->array()->items($schema->string())->required(),
                'dont' => $schema->array()->items($schema->string())->required(),
                'narrative_md' => $schema->string()->required(),
            ];
        };
    }

    private function systemInstructions(): string
    {
        return <<<'TEXT'
You are a senior design director writing a grounded, evidence-backed Taste Profile for a web design project.
Strictly obey these rules:
1. Return ONLY valid JSON matching the required schema.
2. Every item in `likes` MUST use an exact `attribute` and `value` from `exporter.likes`.
3. Every item in `dislikes` MUST use an exact `attribute` and `value` from `exporter.dislikes`.
4. Every item in `neutral` MUST use an `attribute` from `exporter.neutral`.
5. Every item in `unclear` MUST use an `attribute` from `exporter.unclear`.
6. Copy `confidence` from the exporter entry. Do not invent confidence numbers.
7. Every ID in `evidence` MUST come from `valid_evidence_design_ids` with the matching verdict (`like` for likes, `dislike` for dislikes). Never cite a disliked design as evidence for a like, or vice versa.
8. If `mixed_taste` is true and two clusters are provided, describe two distinct directions in `directions` with shares summing to 1.0; otherwise provide one primary direction with share 1.0.
9. Write `narrative_md` as 3-6 concise, actionable Markdown paragraphs for designers, grounded in the swiped designs, chip counts, comments, and project brief.
TEXT;
    }

    private function buildPrompt(ProfileWriterInput $input): string
    {
        $validLikeIds = [];
        $validDislikeIds = [];

        foreach ($input->sessionVerdictByDesignId as $designId => $verdict) {
            if ($verdict === 'like') {
                $validLikeIds[] = $designId;
            } elseif ($verdict === 'dislike') {
                $validDislikeIds[] = $designId;
            }
        }

        $payload = [
            'project' => [
                'name' => $input->project->name,
                'client_name' => $input->project->client_name,
                'industry' => $input->project->industry,
                'brief' => $input->project->brief,
            ],
            'exporter' => $input->exporterPayload,
            'valid_evidence_design_ids' => [
                'like' => $validLikeIds,
                'dislike' => $validDislikeIds,
            ],
            'top_liked_designs' => $input->topLikedDesigns,
            'top_disliked_designs' => $input->topDislikedDesigns,
            'chips_counts' => $input->chipsCounts,
            'comments' => $input->comments,
            'mixed_taste' => $input->mixedTaste,
            'mixed_taste_clusters' => $input->mixedTasteClusters,
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return "Generate the grounded Taste Profile JSON from this evaluation session data:\n\n".$json;
    }
}
