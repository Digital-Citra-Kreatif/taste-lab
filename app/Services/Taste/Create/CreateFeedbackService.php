<?php

declare(strict_types=1);

namespace App\Services\Taste\Create;

use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Generation;
use App\Models\Taste\Swipe;
use App\Services\Taste\Create\Contracts\GenerationTagger;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\Evaluation\EngineSettingsFactory;
use App\Services\Taste\Evaluation\FeatureSpaceBuilder;
use App\Services\Taste\Evaluation\PosteriorCodec;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use TasteLab\PreferenceEngine\Model\PreferenceModel;

/**
 * Direction like/dislike on the review sheet (SPEC §10.4): recorded as a
 * swipe in the special `generation` round (round = -1) of the active
 * session, updating its posterior via the Evaluate engine's model.
 */
final readonly class CreateFeedbackService
{
    public function __construct(
        private GenerationTagger $tagger,
        private FeatureSpaceBuilder $featureSpaces,
        private EngineSettingsFactory $settingsFactory,
    ) {}

    public function record(Generation $generation, SwipeVerdict $verdict): Swipe
    {
        return DB::transaction(function () use ($generation, $verdict): Swipe {
            $existing = Swipe::query()
                ->where('generation_id', $generation->id)
                ->notUndone()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $session = $this->resolveSession($generation);
            $locked = EvaluationSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();

            $space = $this->featureSpaces->build($locked->taxonomy_version);
            $settings = $this->settingsFactory->fromSession($locked);
            $posteriorBefore = PosteriorCodec::decode($locked->posterior, $space, $settings);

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
                throw new \RuntimeException('Could not build a feature vector for generation feedback.');
            }

            $model = new PreferenceModel($settings);
            $prediction = $model->predict($posteriorBefore, $features);
            $posterior = $model->update($posteriorBefore, $features, EvaluateService::toEngineVerdict($verdict));

            $position = ((int) Swipe::query()
                ->where('session_id', $locked->id)
                ->where('round', -1)
                ->count()) + 1;

            $swipe = new Swipe([
                'session_id' => $locked->id,
                'generation_id' => $generation->id,
                'round' => -1,
                'position' => $position,
                'verdict' => $verdict,
                'predicted_p' => $prediction->probability,
                'posterior_before' => $posteriorBefore->toArray(),
            ]);
            $swipe->save();

            $locked->posterior = $posterior->toArray();
            $locked->save();

            return $swipe;
        });
    }

    private function resolveSession(Generation $generation): EvaluationSession
    {
        $project = $generation->project()->firstOrFail();
        $session = $project->activeSession;

        if ($session === null && $generation->profile_id !== null) {
            $session = $generation->profile?->session()?->first();
        }

        if ($session === null) {
            throw new \RuntimeException('No active evaluation session to record generation feedback against.');
        }

        if ($session->status === SessionStatus::Archived) {
            throw new \RuntimeException('The evaluation session is archived; restore it before recording generation feedback.');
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
