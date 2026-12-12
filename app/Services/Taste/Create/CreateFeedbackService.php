<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use App\Enums\Taste\ProfileStatus;
use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeKind;
use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Generation;
use App\Models\Taste\Profile;
use App\Models\Taste\Swipe;
use App\Services\Taste\Create\Contracts\GenerationTagger;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Evaluation\PosteriorCodec;
use App\Services\Taste\Profile\ProfileReviewService;
use App\Services\Taste\Profile\ProfileWriterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use TasteLab\PreferenceEngine\Model\PreferenceModel;

/**
 * Direction like/dislike on the review sheet.
 *
 * A vote is an explicit `generation`-kind observation (never round -1,
 * which strict MySQL rejects), ordered by the session evidence
 * sequence and carrying its own stored feature vector. It is bound to
 * the session that produced the generation (via the generation's
 * profile): a vote arriving after that session was reset/archived is
 * rejected instead of silently landing on the new active session.
 * Tagging (network) happens outside the session lock; the lock is
 * taken only to commit. Refits always start from the session's
 * immutable initial prior, so the vote is counted exactly once.
 *
 * The vote updates the originating session and materializes a reviewed
 * draft profile revision; the confirmed profile — the only input the
 * next Create run reads — is untouched until someone confirms the
 * draft on the review board.
 */
final readonly class CreateFeedbackService
{
    public function __construct(
        private GenerationTagger $tagger,
        private FeatureSpaceBuilder $featureSpaces,
        private EngineSettingsFactory $settingsFactory,
        private EvaluateService $evaluate,
        private ProfileWriterService $writer,
        private ProfileReviewService $review,
    ) {}

    public function record(Generation $generation, SwipeVerdict $verdict): Swipe
    {
        $existing = Swipe::query()
            ->where('generation_id', $generation->id)
            ->notUndone()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $originating = $this->resolveOriginatingSession($generation);

        if ($originating->status === SessionStatus::Archived) {
            throw new RuntimeException('The evaluation session that produced this generation was reset; the vote was rejected instead of being applied to a different session.');
        }

        // Tag outside any lock: this may call the Decisions API.
        $foldPath = $this->foldAbsolutePath($generation);
        $features = null;

        if ($foldPath !== null) {
            try {
                $features = $this->tagger->tag($generation, $foldPath);
            } catch (\Throwable) {
                $features = null;
            }
        }

        $features ??= app(TraitFallbackGenerationTagger::class)->tag(
            $generation,
            $foldPath ?? '',
        );

        if ($features === null) {
            throw new RuntimeException('Could not build a feature vector for generation feedback.');
        }

        $swipe = DB::transaction(function () use ($generation, $verdict, $features, $originating): Swipe {
            $existingLocked = Swipe::query()
                ->where('generation_id', $generation->id)
                ->notUndone()
                ->first();

            if ($existingLocked !== null) {
                return $existingLocked;
            }

            $locked = EvaluationSession::query()->whereKey($originating->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === SessionStatus::Archived) {
                throw new RuntimeException('The evaluation session that produced this generation was reset; the vote was rejected instead of being applied to a different session.');
            }

            $space = $this->featureSpaces->build($locked->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($locked);
            $posteriorBefore = PosteriorCodec::decode($locked->posterior, $space, $settings);

            $model = new PreferenceModel($settings);
            $prediction = $model->predict($posteriorBefore, $features);
            $posterior = $model->update($posteriorBefore, $features, EvaluateService::toEngineVerdict($verdict));

            $revisionBefore = (int) ($locked->evidence_revision ?? 0);

            $swipe = new Swipe([
                'session_id' => $locked->id,
                'generation_id' => $generation->id,
                'kind' => SwipeKind::Generation,
                'evidence_sequence' => EvaluateService::nextEvidenceSequence($locked->id),
                'capture_id' => null,
                'feature_space_hash' => $features->featureSpaceHash,
                'feature_vector' => EvaluateService::featureSnapshot($features),
                'revision_before' => $revisionBefore,
                'round' => $locked->round,
                'position' => Swipe::query()
                    ->where('session_id', $locked->id)
                    ->notUndone()
                    ->inRound($locked->round)
                    ->count(),
                'verdict' => $verdict,
                'predicted_p' => $prediction->probability,
                'posterior_before' => $posteriorBefore->toArray(),
            ]);
            $swipe->save();

            $locked->posterior = $posterior->toArray();
            $locked->evidence_revision = $revisionBefore + 1;

            $flags = is_array($locked->flags) ? $locked->flags : [];
            $flags['generation_feedback_pending_revision'] = $locked->evidence_revision;
            $locked->flags = $flags;
            $locked->save();

            // Deterministic refit from the immutable initial prior over
            // snapshots (generation included exactly once, in sequence).
            $this->evaluate->refitFromEvidence($locked);

            return $swipe;
        });

        $this->materializeReviewedDraft($originating->id);

        return $swipe;
    }

    /**
     * Bring a draft profile revision in line with the refitted session.
     * A confirmed profile is never mutated: it is branched copy-on-write
     * and the branch must be confirmed on the review board before the
     * next Create run can use its weights.
     */
    private function materializeReviewedDraft(string $sessionId): void
    {
        $session = EvaluationSession::query()->find($sessionId);
        if ($session === null) {
            return;
        }

        $latest = Profile::query()
            ->where('project_id', $session->project_id)
            ->where('session_id', $session->id)
            ->orderByDesc('version')
            ->first();

        if ($latest === null) {
            return;
        }

        $target = $latest->status === ProfileStatus::Draft
            ? $latest
            : $this->review->ensureEditableDraft($latest);

        // syncEffectiveState recomputes export/weights from the refitted
        // session and stamps the current evidence revision (and stale
        // flag if comments are still pending parse).
        $this->writer->syncEffectiveState($target);
    }

    private function resolveOriginatingSession(Generation $generation): EvaluationSession
    {
        // The generation's profile names the session that produced it.
        // Prefer it over whatever session happens to be active now, so a
        // delayed vote can never land on a reset successor session.
        if ($generation->profile_id !== null) {
            $session = $generation->profile?->session()->first();

            if ($session !== null) {
                return $session;
            }
        }

        $project = $generation->project()->firstOrFail();
        $session = $project->activeSession;

        if ($session === null) {
            throw new RuntimeException('No evaluation session to record generation feedback against.');
        }

        return $session;
    }

    private function foldAbsolutePath(Generation $generation): ?string
    {
        $screenshots = is_array($generation->screenshots) ? $generation->screenshots : [];
        $relative = $screenshots['fold'] ?? null;

        if (! is_string($relative) || $relative === '') {
            return null;
        }

        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));

        return $disk->exists($relative) ? $disk->path($relative) : null;
    }
}
