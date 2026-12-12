<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use App\Enums\Taste\SessionStatus;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\Profile;
use App\Models\Taste\Project;
use App\Models\User;
use App\Services\Taste\Profile\ProfileReviewService;
use App\Services\Taste\Profile\ProfileWriterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use TasteLab\Admin\Http\Requests\RefineProfileRequest;
use TasteLab\Admin\Http\Requests\UpdateMoodboardRequest;
use TasteLab\Admin\Http\Requests\UpdateProfileNarrativeRequest;
use TasteLab\Admin\Http\Requests\UpdateProfileNotesRequest;
use TasteLab\Admin\Http\Requests\UpsertProfileOverrideRequest;
use TasteLab\Admin\Support\ProfilePresenter;
use TasteLab\Ai\Exceptions\BudgetExceededException;
use TasteLab\Ai\Exceptions\TierCallFailedException;
use TasteLab\PreferenceEngine\Model\OverrideDirection;

/**
 * Serves the Profile Review Board and handles overrides, moodboard curation,
 * narrative/notes edits, writer regeneration, targeted refinement, confirmation,
 * and copy-on-write branching (SPEC §9.2–9.4).
 */
final class ProjectProfilesController
{
    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        /** @var User $user */
        $user = $request->user();

        $selected = null;
        $requestedVersion = $request->integer('version');
        $requestedProfileId = $request->string('profile')->value();

        if ($requestedProfileId !== '') {
            $selected = $project->profiles()->whereKey($requestedProfileId)->firstOrFail();
        } elseif ($requestedVersion > 0) {
            $selected = $project->profiles()->where('version', $requestedVersion)->firstOrFail();
        }

        return Inertia::render(
            'Taste/Projects/Profile',
            ProfilePresenter::boardProps($project, $selected, $user),
        );
    }

    public function show(Request $request, Project $project, Profile $profile): Response
    {
        Gate::authorize('view', $project);
        abort_unless($profile->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render(
            'Taste/Projects/Profile',
            ProfilePresenter::boardProps($project, $profile, $user),
        );
    }

    public function generate(
        Request $request,
        Project $project,
        ProfileWriterService $writer,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);

        $session = $project->activeSession;
        if ($session === null || $session->status !== SessionStatus::Concluded) {
            $message = 'Conclude an evaluation session before generating a taste profile.';
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        try {
            $profile = $writer->generateForSession($session);
        } catch (BudgetExceededException|TierCallFailedException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($this->wantsPlainJson($request)) {
            return response()->json(['profile_id' => $profile->id, 'version' => $profile->version], 201);
        }

        return redirect()
            ->route('sunrice.admin.taste.projects.profiles.show', [$project, $profile])
            ->with('success', "Profile v{$profile->version} generated.");
    }

    public function upsertOverride(
        UpsertProfileOverrideRequest $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        abort_unless($profile->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();

        $direction = OverrideDirection::from($request->string('direction')->value());
        $strength = $request->has('strength') && $request->input('strength') !== null
            ? (float) $request->input('strength')
            : null;

        try {
            $updated = $review->upsertOverride(
                profile: $profile,
                feature: $request->string('feature')->value(),
                direction: $direction,
                strength: $strength,
                actor: $user,
            );
        } catch (InvalidArgumentException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['feature' => $exception->getMessage()]);
        }

        return $this->redirectOrJsonAfterMutation($request, $project, $profile, $updated, 'Override saved.');
    }

    public function destroyOverride(
        Request $request,
        Project $project,
        Profile $profile,
        string $feature,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);
        abort_unless($profile->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();
        $updated = $review->removeOverride($profile, $feature, $user);

        return $this->redirectOrJsonAfterMutation($request, $project, $profile, $updated, 'Override reset.');
    }

    public function updateMoodboard(
        UpdateMoodboardRequest $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        abort_unless($profile->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();
        $action = $request->string('action')->value();

        $updated = $review->updateMoodboard(
            profile: $profile,
            designId: $request->string('design_id')->value(),
            action: $action,
            actor: $user,
        );

        $message = match ($action) {
            'pin' => 'Pinned as "This is exactly it".',
            'unpin' => 'Removed moodboard pin.',
            'exclude' => 'Reference excluded from Create pool.',
            default => 'Reference restored to moodboard.',
        };

        return $this->redirectOrJsonAfterMutation($request, $project, $profile, $updated, $message);
    }

    public function updateNarrative(
        UpdateProfileNarrativeRequest $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        abort_unless($profile->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();
        $updated = $review->updateNarrative(
            profile: $profile,
            narrativeMd: $request->string('narrative_md')->value(),
            actor: $user,
        );

        return $this->redirectOrJsonAfterMutation($request, $project, $profile, $updated, 'Narrative saved.');
    }

    public function updateNotes(
        UpdateProfileNotesRequest $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        abort_unless($profile->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();
        $notes = $request->input('notes');

        $updated = $review->updateNotes(
            profile: $profile,
            notes: is_string($notes) ? $notes : null,
            actor: $user,
        );

        return $this->redirectOrJsonAfterMutation($request, $project, $profile, $updated, 'Notes saved.');
    }

    public function markClaim(
        Request $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);
        abort_unless($profile->project_id === $project->id, 404);

        /** @var array{feature: string, review: string} $validated */
        $validated = $request->validate([
            'feature' => ['required', 'string'],
            'review' => ['required', 'string', 'in:wrong,depends,doesnt_matter'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $updated = $review->markClaim($profile, $validated['feature'], $validated['review'], $user);
        } catch (InvalidArgumentException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['feature' => $exception->getMessage()]);
        }

        return $this->redirectOrJsonAfterMutation($request, $project, $profile, $updated, 'Claim marked.');
    }

    public function correctComment(
        Request $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);
        abort_unless($profile->project_id === $project->id, 404);

        /** @var array{swipe_id: string, group: string, direction: string|null} $validated */
        $validated = $request->validate([
            'swipe_id' => ['required', 'string'],
            'group' => ['required', 'string'],
            'direction' => ['nullable', 'string', 'in:like,dislike'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $updated = $review->correctCommentInterpretation(
                $profile,
                $validated['swipe_id'],
                $validated['group'],
                $validated['direction'] ?? null,
                $user,
            );
        } catch (InvalidArgumentException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['group' => $exception->getMessage()]);
        }

        return $this->redirectOrJsonAfterMutation($request, $project, $profile, $updated, 'Comment reading corrected.');
    }

    public function regenerate(
        Request $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);
        abort_unless($profile->project_id === $project->id, 404);

        /** @var array{replace_narrative?: bool} $validated */
        $validated = $request->validate([
            'replace_narrative' => ['nullable', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $replaceNarrative = (bool) ($validated['replace_narrative'] ?? false);

        try {
            $updated = $review->regenerateText($profile, $replaceNarrative, $user);
        } catch (BudgetExceededException|TierCallFailedException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        return $this->redirectOrJsonAfterMutation($request, $project, $profile, $updated, 'Profile text regenerated.');
    }

    public function refine(
        RefineProfileRequest $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        abort_unless($profile->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();
        /** @var list<string> $focus */
        $focus = array_values(array_filter(
            is_array($request->input('focus')) ? $request->input('focus') : [],
            'is_string',
        ));

        try {
            $roundSize = $request->boolean('targeted') ? 5 : null;
            $session = $review->refineWithMoreSwipes($profile, $focus, $user, $roundSize);
        } catch (InvalidLifecycleTransitionException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        $swipeUrl = route('sunrice.admin.taste.projects.swipe', $project);

        if ($this->wantsPlainJson($request)) {
            return response()->json([
                'session_id' => $session->id,
                'round' => $session->round,
                'round_queue' => $session->round_queue,
                'redirect' => $swipeUrl,
            ]);
        }

        return redirect()->to($swipeUrl);
    }

    public function confirm(
        Request $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);
        abort_unless($profile->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();

        try {
            $confirmed = $review->confirm($profile, $user);
        } catch (InvalidLifecycleTransitionException $exception) {
            if ($this->wantsPlainJson($request)) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        if ($this->wantsPlainJson($request)) {
            return response()->json([
                'profile_id' => $confirmed->id,
                'version' => $confirmed->version,
                'status' => $confirmed->status->value,
            ]);
        }

        return redirect()
            ->route('sunrice.admin.taste.projects.profiles.show', [$project, $confirmed])
            ->with('success', "Profile v{$confirmed->version} confirmed.");
    }

    public function branch(
        Request $request,
        Project $project,
        Profile $profile,
        ProfileReviewService $review,
    ): RedirectResponse|JsonResponse {
        Gate::authorize('manageEvaluation', $project);
        abort_unless($profile->project_id === $project->id, 404);

        /** @var User $user */
        $user = $request->user();
        $draft = $review->ensureEditableDraft($profile, $user);

        if ($this->wantsPlainJson($request)) {
            return response()->json([
                'profile_id' => $draft->id,
                'version' => $draft->version,
                'status' => $draft->status->value,
            ], 201);
        }

        return redirect()
            ->route('sunrice.admin.taste.projects.profiles.show', [$project, $draft])
            ->with('success', "Created editable draft v{$draft->version}.");
    }

    private function redirectOrJsonAfterMutation(
        Request $request,
        Project $project,
        Profile $original,
        Profile $updated,
        string $message,
    ): RedirectResponse|JsonResponse {
        if ($this->wantsPlainJson($request)) {
            return response()->json([
                'profile_id' => $updated->id,
                'version' => $updated->version,
                'status' => $updated->status->value,
                'branched' => $updated->id !== $original->id,
            ]);
        }

        $flashMessage = $updated->id !== $original->id
            ? "{$message} Created draft v{$updated->version} (copy-on-write)."
            : $message;

        return redirect()
            ->route('sunrice.admin.taste.projects.profiles.show', [$project, $updated])
            ->with('success', $flashMessage);
    }

    private function wantsPlainJson(Request $request): bool
    {
        return $request->expectsJson() && ! $request->header('X-Inertia');
    }
}
