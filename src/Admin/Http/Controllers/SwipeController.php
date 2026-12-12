<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use App\Enums\Taste\SessionStatus;
use App\Enums\Taste\SwipeVerdict;
use App\Enums\Taste\SwipeWhyChip;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Project;
use App\Models\User;
use App\Services\Taste\Contracts\SwipeSessionDriver;
use App\Services\Taste\Data\RecordSwipeInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use TasteLab\Admin\Http\Requests\StoreSwipeRequest;

final class SwipeController
{
    public function show(Request $request, Project $project, SwipeSessionDriver $driver): Response
    {
        Gate::authorize('manageEvaluation', $project);

        $project->loadMissing('activeSession');
        $session = $project->activeSession;

        $initialState = $session !== null ? $driver->next($session, false)->toArray() : null;

        return Inertia::render('Taste/Projects/Swipe', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'client_name' => $project->client_name,
                'status' => $project->status->value,
                'brief' => $project->brief,
            ],
            'session' => $session !== null ? [
                'id' => $session->id,
                'status' => $session->status->value,
                'round' => $session->round,
                'seed' => $session->seed,
            ] : null,
            'initialState' => $initialState,
            'whyChips' => SwipeWhyChip::options(),
            'profileUrl' => route('sunrice.admin.taste.projects.profile', $project, false),
            'evaluationUrl' => route('sunrice.admin.taste.projects.evaluation', $project, false),
        ]);
    }

    public function next(Request $request, EvaluationSession $session, SwipeSessionDriver $driver): JsonResponse
    {
        Gate::authorize('manageEvaluation', $session->project);

        try {
            $response = $driver->next($session, $request->boolean('advance'));
        } catch (InvalidLifecycleTransitionException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json($response->toArray());
    }

    public function storeSwipe(
        StoreSwipeRequest $request,
        EvaluationSession $session,
        SwipeSessionDriver $driver,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();

        $designId = $request->string('design_id')->value();
        $verdict = SwipeVerdict::from($request->string('verdict')->value());

        /** @var list<string> $chips */
        $chips = array_values(array_map(
            static fn (mixed $chip): string => (string) $chip,
            (array) $request->input('chips', []),
        ));

        $rawComment = $request->input('comment');
        $comment = is_string($rawComment) && trim($rawComment) !== '' ? trim($rawComment) : null;

        $rawDwell = $request->input('dwell_ms');
        $dwellMs = is_numeric($rawDwell) ? (int) $rawDwell : null;

        $headerKey = $request->header('Idempotency-Key');
        $idempotencyKey = is_string($headerKey) && $headerKey !== '' ? $headerKey : "{$session->id}:{$designId}";

        $input = new RecordSwipeInput(
            designId: $designId,
            verdict: $verdict,
            chips: $chips,
            comment: $comment,
            dwellMs: $dwellMs,
            expanded: $request->boolean('expanded'),
            viewedMobile: $request->boolean('viewed_mobile'),
            idempotencyKey: $idempotencyKey,
        );

        try {
            $result = $driver->recordSwipe($session, $input, $user);
        } catch (InvalidLifecycleTransitionException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(
            $result->toArray(),
            $result->idempotentReplay ? 200 : 201,
        );
    }

    public function destroyLastSwipe(
        Request $request,
        EvaluationSession $session,
        SwipeSessionDriver $driver,
    ): JsonResponse {
        Gate::authorize('manageEvaluation', $session->project);

        /** @var User|null $user */
        $user = $request->user();

        try {
            $result = $driver->undoLastSwipe($session, $user);
        } catch (InvalidLifecycleTransitionException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json($result->toArray());
    }

    public function finish(
        Request $request,
        EvaluationSession $session,
        SwipeSessionDriver $driver,
    ): JsonResponse {
        Gate::authorize('manageEvaluation', $session->project);

        /** @var User|null $user */
        $user = $request->user();

        try {
            $result = $driver->finish($session, $user);
        } catch (InvalidLifecycleTransitionException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json($result->toArray());
    }

    public function summary(Request $request, EvaluationSession $session, SwipeSessionDriver $driver): JsonResponse
    {
        Gate::authorize('manageEvaluation', $session->project);

        if ($session->status === SessionStatus::Archived) {
            return response()->json(['message' => 'Archived sessions do not have an active summary.'], 422);
        }

        return response()->json($driver->summary($session)->toArray());
    }
}
