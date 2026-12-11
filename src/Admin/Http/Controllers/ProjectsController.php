<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use App\Enums\Taste\ProjectStatus;
use App\Exceptions\Taste\InvalidLifecycleTransitionException;
use App\Models\Taste\Project;
use App\Models\User;
use App\Services\Taste\EvaluationSessionService;
use App\Support\Taste\IndustryOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Sunrice\Admin\Activity\ActivityLog;
use TasteLab\Admin\Http\Requests\StoreProjectRequest;
use TasteLab\Admin\Http\Requests\UpdateProjectRequest;
use TasteLab\Admin\Support\ProjectPresenter;

final class ProjectsController
{
    public function __construct(
        private readonly ActivityLog $activity,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Project::class);

        /** @var User $user */
        $user = $request->user();
        $industries = IndustryOptions::all();

        $scope = $request->string('scope')->value() === 'mine' ? 'mine' : 'all';
        $statusParam = $request->string('status')->value();
        $status = ProjectStatus::tryFrom($statusParam);
        $search = trim($request->string('search')->value());
        $trashed = $request->boolean('trashed');

        $query = $trashed ? Project::onlyTrashed() : Project::query();

        $query->with([
            'owner:id,name',
            'activeSession.startFromProfile.project:id,name',
            'activeSession.archivedByUser:id,name',
            'confirmedProfile:id,version,confirmed_at',
        ]);

        if ($scope === 'mine') {
            $query->where('owner_id', $user->id);
        }

        if ($status !== null) {
            $query->where('status', $status->value);
        }

        if ($search !== '') {
            $query->where(function (Builder $builder) use ($search): void {
                $like = '%'.$search.'%';
                $builder->where('name', 'like', $like)
                    ->orWhere('client_name', 'like', $like)
                    ->orWhere('brief', 'like', $like);
            });
        }

        $projects = $query
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Project $project): array => ProjectPresenter::formatProject($project, $industries));

        $trashedCount = Project::onlyTrashed()
            ->when($scope === 'mine', fn (Builder $builder) => $builder->where('owner_id', $user->id))
            ->count();

        return Inertia::render('Taste/Projects/Index', [
            'projects' => $projects,
            'filters' => [
                'scope' => $scope,
                'status' => $status !== null ? $status->value : 'all',
                'search' => $search,
                'trashed' => $trashed,
            ],
            'trashedCount' => $trashedCount,
            'statuses' => array_map(
                fn (ProjectStatus $case): string => $case->value,
                ProjectStatus::cases(),
            ),
            'industries' => $industries,
            'canManage' => $user->can('create', Project::class),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', Project::class);

        return Inertia::render('Taste/Projects/Create', [
            'industries' => IndustryOptions::all(),
        ]);
    }

    public function store(StoreProjectRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $project = Project::query()->create([
            ...$request->validated(),
            'owner_id' => $user->id,
            'status' => ProjectStatus::Draft,
        ]);

        $this->activity->record('created', 'taste_project', $project, $project->name);

        return redirect()
            ->route('sunrice.admin.taste.projects.show', $project)
            ->with('success', 'Project created.');
    }

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        /** @var User $user */
        $user = $request->user();

        $requestedTab = $request->string('tab')->value();
        $allowedTabs = ['brief', 'evaluation', 'profile', 'create', 'history'];
        $activeTab = in_array($requestedTab, $allowedTabs, true) ? $requestedTab : 'brief';

        return Inertia::render('Taste/Projects/Show', ProjectPresenter::showProps($project, $user, $activeTab));
    }

    public function edit(Project $project): Response
    {
        Gate::authorize('update', $project);

        $industries = IndustryOptions::all();

        return Inertia::render('Taste/Projects/Edit', [
            'project' => ProjectPresenter::formatProject($project, $industries),
            'industries' => $industries,
        ]);
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        $project->fill($request->validated());

        /** @var list<string> $changed */
        $changed = array_keys($project->getDirty());
        $project->save();

        $this->activity->updated('taste_project', $project, $project->name, $changed);

        return redirect()
            ->route('sunrice.admin.taste.projects.show', $project)
            ->with('success', 'Project updated.');
    }

    public function destroy(Project $project): RedirectResponse
    {
        Gate::authorize('delete', $project);

        $project->delete();

        $this->activity->record('archived', 'taste_project', $project, $project->name);

        return redirect()
            ->route('sunrice.admin.taste.projects.index')
            ->with('success', 'Project archived.')
            ->with('success_action', [
                'label' => 'Restore',
                'url' => route('sunrice.admin.taste.projects.restore', $project),
            ]);
    }

    public function restore(Project $project): RedirectResponse
    {
        Gate::authorize('restore', $project);

        if ($project->trashed()) {
            $project->restore();
            $this->activity->record('restored', 'taste_project', $project, $project->name);
        }

        return back()->with('success', 'Project restored.');
    }

    public function transitionStatus(
        Request $request,
        Project $project,
        EvaluationSessionService $sessions,
    ): RedirectResponse {
        Gate::authorize('update', $project);

        /** @var array{status: string} $validated */
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::enum(ProjectStatus::class)],
        ]);

        try {
            $sessions->transitionStatus($project, ProjectStatus::from($validated['status']));
        } catch (InvalidLifecycleTransitionException $exception) {
            return back()->withErrors(['status' => $exception->getMessage()]);
        }

        return back()->with('success', 'Project status updated.');
    }
}
