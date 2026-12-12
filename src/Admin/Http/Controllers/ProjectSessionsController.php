<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use App\Enums\Taste\SessionStartMode;
use App\Exceptions\Taste\ActiveSessionAlreadyExistsException;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\EvaluationSession;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\User;
use App\Services\Taste\Contracts\SwipeSessionDriver;
use App\Services\Taste\EvaluateService;
use App\Services\Taste\EvaluationSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use TasteLab\Admin\Http\Requests\ResetSessionRequest;
use TasteLab\Admin\Http\Requests\StartSessionRequest;
use TasteLab\Admin\Support\ProjectPresenter;

final class ProjectSessionsController
{
    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('manageEvaluation', $project);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render(
            'Taste/Projects/Evaluation',
            ProjectPresenter::showProps($project, $user, 'evaluation'),
        );
    }

    public function start(
        StartSessionRequest $request,
        Project $project,
        EvaluationSessionService $sessions,
    ): RedirectResponse|JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $mode = SessionStartMode::from($request->string('start_mode')->value());
        $fromProfileId = $request->input('start_from_profile_id');
        $fromProfile = is_string($fromProfileId) && $fromProfileId !== ''
            ? Profile::query()->find($fromProfileId)
            : null;

        try {
            $session = $sessions->start($project, $user, $mode, $fromProfile, $user);
        } catch (ActiveSessionAlreadyExistsException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 409);
            }

            return back()->with('error', $exception->getMessage());
        } catch (InvalidLifecycleTransitionException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['start_mode' => $exception->getMessage()]);
        }

        if ($this->wantsPlainJson($request)) {
            return response()->json(['session_id' => $session->id], 201);
        }

        return redirect()
            ->route('sunrice.admin.taste.projects.evaluation', $project)
            ->with('success', 'Evaluation session started.');
    }

    public function reset(
        ResetSessionRequest $request,
        Project $project,
        EvaluationSessionService $sessions,
    ): RedirectResponse|JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $mode = SessionStartMode::from($request->string('start_mode')->value() ?: SessionStartMode::Blank->value);
        $fromProfileId = $request->input('start_from_profile_id');
        $fromProfile = is_string($fromProfileId) && $fromProfileId !== ''
            ? Profile::query()->find($fromProfileId)
            : null;
        $reason = $request->input('reason');

        try {
            $session = $sessions->reset(
                project: $project,
                swiper: $user,
                actor: $user,
                reason: is_string($reason) ? $reason : null,
                mode: $mode,
                fromProfile: $fromProfile,
            );
        } catch (InvalidLifecycleTransitionException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['reason' => $exception->getMessage()]);
        }

        if ($this->wantsPlainJson($request)) {
            return response()->json(['session_id' => $session->id], 201);
        }

        return redirect()
            ->route('sunrice.admin.taste.projects.evaluation', $project)
            ->with('success', 'Previous session archived and new evaluation started.');
    }

    public function restore(
        Request $request,
        Project $project,
        EvaluationSession $session,
        EvaluationSessionService $sessions,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);
        abort_unless($session->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();

        try {
            $restored = $sessions->restore($session, $user);
        } catch (InvalidLifecycleTransitionException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($this->wantsPlainJson($request)) {
            return response()->json(['session_id' => $restored->id]);
        }

        return redirect()
            ->route('sunrice.admin.taste.projects.evaluation', $project)
            ->with('success', 'Evaluation session restored.');
    }

    public function conclude(
        Request $request,
        Project $project,
        EvaluationSession $session,
        EvaluateService $evaluate,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);
        abort_unless($session->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();

        try {
            // The project panel routes through the same final assessment
            // as the swipe Finish button: non-skip minimum enforced,
            // refit first, explicit stop reason recorded.
            $concluded = $evaluate->finish($session, $user);
        } catch (InvalidLifecycleTransitionException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($this->wantsPlainJson($request)) {
            return response()->json(['session_id' => $concluded->id, 'status' => $concluded->status->value, 'stop_reason' => $concluded->stop_reason?->value]);
        }

        return back()->with('success', 'Evaluation session concluded.');
    }

    public function reopen(
        Request $request,
        Project $project,
        EvaluationSession $session,
        SwipeSessionDriver $driver,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);
        abort_unless($session->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();

        try {
            $reopened = $driver->keepGoing($session, $user);
        } catch (InvalidLifecycleTransitionException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($this->wantsPlainJson($request)) {
            return response()->json(['session_id' => $reopened->id, 'status' => $reopened->status->value]);
        }

        return back()->with('success', 'Evaluation session resumed.');
    }

    private function wantsPlainJson(Request $request): bool
    {
        return $request->expectsJson() && ! $request->header('X-Inertia');
    }
}
