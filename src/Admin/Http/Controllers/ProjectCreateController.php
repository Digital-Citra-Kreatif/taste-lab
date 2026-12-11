<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use App\Enums\Taste\GenerationKind;
use App\Jobs\Taste\RecordGenerationFeedbackJob;
use App\Jobs\Taste\RunCreateJob;
use App\Models\Taste\Generation;
use App\Models\Taste\Project;
use App\Models\User;
use App\Services\Taste\Create\TokenExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use TasteLab\Admin\Http\Requests\StartCreateRunRequest;
use TasteLab\Admin\Http\Requests\VoteGenerationRequest;
use TasteLab\Admin\Permissions;
use TasteLab\Admin\Support\CreatePresenter;
use ZipArchive;

/**
 * Create review sheet + run dispatch + exports (SPEC §10.2.8, §10.4, §10.5).
 */
final class ProjectCreateController
{
    public function __construct(
        private readonly TokenExporter $tokenExporter,
    ) {}

    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Taste/Projects/CreateRuns', CreatePresenter::pageProps($project, $user));
    }

    public function store(StartCreateRunRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('view', $project);

        abort_unless($request->user()?->can(Permissions::CREATE_RUN) === true, 403);

        RunCreateJob::dispatch(
            $project->id,
            $project->confirmed_profile_id,
            ['generate_images' => (bool) $request->boolean('generate_images')],
        );

        return back()->with('success', 'Create run queued. Progress will appear here.');
    }

    public function status(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        $latest = Generation::query()
            ->where('project_id', $project->id)
            ->where('kind', GenerationKind::Brief->value)
            ->orderByDesc('created_at')
            ->first();

        if ($latest === null) {
            return response()->json(['status' => 'idle', 'progress' => null]);
        }

        $output = is_array($latest->output) ? $latest->output : [];

        return response()->json([
            'id' => $latest->id,
            'status' => $latest->status->value,
            'progress' => is_array($output['progress'] ?? null) ? $output['progress'] : null,
            'error' => $latest->error,
        ]);
    }

    public function vote(VoteGenerationRequest $request, Project $project, Generation $generation): RedirectResponse
    {
        Gate::authorize('view', $project);
        abort_unless($generation->project_id === $project->id, 404);
        abort_unless($request->user()?->can(Permissions::CREATE_RUN) === true, 403);

        RecordGenerationFeedbackJob::dispatch($generation->id, $request->string('verdict')->value());

        return back()->with('success', 'Feedback recorded — the profile keeps learning from it.');
    }

    public function screenshot(Request $request, Project $project, Generation $generation, string $variant): BinaryFileResponse|SymfonyResponse
    {
        Gate::authorize('view', $project);
        abort_unless($generation->project_id === $project->id, 404);
        abort_unless(in_array($variant, ['fold', 'full', 'mobile'], true), 404);

        $screenshots = is_array($generation->screenshots) ? $generation->screenshots : [];
        $relative = $screenshots[$variant] ?? null;
        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));

        if (! is_string($relative) || ! $disk->exists($relative)) {
            abort(404, 'Screenshot not found.');
        }

        return response()->file($disk->path($relative), ['Content-Type' => 'image/png']);
    }

    public function image(Request $request, Project $project, Generation $generation): BinaryFileResponse|SymfonyResponse
    {
        Gate::authorize('view', $project);
        abort_unless($generation->project_id === $project->id, 404);

        $output = is_array($generation->output) ? $generation->output : [];
        $relative = $output['path'] ?? null;
        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));

        if (! is_string($relative) || ! $disk->exists($relative)) {
            abort(404, 'Image not found.');
        }

        return response()->file($disk->path($relative), ['Content-Type' => (string) ($output['mime'] ?? 'image/png')]);
    }

    public function html(Request $request, Project $project, Generation $generation): SymfonyResponse
    {
        Gate::authorize('view', $project);
        abort_unless($generation->project_id === $project->id, 404);

        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));

        if ($generation->html_path === null || ! $disk->exists($generation->html_path)) {
            abort(404, 'HTML not found.');
        }

        return response($disk->get($generation->html_path), 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public function exportZip(Request $request, Project $project, Generation $generation): BinaryFileResponse|SymfonyResponse
    {
        Gate::authorize('view', $project);
        abort_unless($generation->project_id === $project->id, 404);
        abort_unless($generation->kind === GenerationKind::Direction, 404);

        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));
        $zipPath = sys_get_temp_dir().'/taste-direction-'.$generation->id.'.zip';
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Could not create ZIP.');
        }

        if ($generation->html_path !== null && $disk->exists($generation->html_path)) {
            $zip->addFile($disk->path($generation->html_path), 'index.html');
        }

        $screenshots = is_array($generation->screenshots) ? $generation->screenshots : [];

        foreach (['fold', 'full', 'mobile'] as $variant) {
            $relative = $screenshots[$variant] ?? null;

            if (is_string($relative) && $disk->exists($relative)) {
                $zip->addFile($disk->path($relative), 'screenshots/'.$variant.'.png');
            }
        }

        $images = Generation::query()
            ->where('parent_id', $generation->id)
            ->where('kind', GenerationKind::Image->value)
            ->get();

        foreach ($images as $index => $image) {
            $output = is_array($image->output) ? $image->output : [];
            $relative = $output['path'] ?? null;

            if (is_string($relative) && $disk->exists($relative)) {
                $extension = pathinfo($relative, PATHINFO_EXTENSION) ?: 'png';
                $zip->addFile($disk->path($relative), sprintf('images/image-%d.%s', $index + 1, $extension));
            }
        }

        $brief = $generation->parent;

        if ($brief !== null) {
            $briefOutput = is_array($brief->output) ? $brief->output : [];
            $briefPayload = is_array($briefOutput['brief'] ?? null) ? $briefOutput['brief'] : [];

            if ($briefPayload !== []) {
                $zip->addFromString('tokens.json', json_encode($this->tokenExporter->toW3cJson($briefPayload), JSON_PRETTY_PRINT) ?: '{}');
                $zip->addFromString('tokens.css', $this->tokenExporter->toCss($briefPayload));
                $zip->addFromString('brief.md', $this->tokenExporter->toBriefMarkdown($briefPayload, $project->name));
            }
        }

        $zip->close();

        return response()->download($zipPath, 'direction-'.$generation->id.'.zip')->deleteFileAfterSend(true);
    }

    public function tokensJson(Request $request, Project $project, Generation $generation): JsonResponse|SymfonyResponse
    {
        Gate::authorize('view', $project);
        $brief = $this->briefPayload($project, $generation);

        return response()->json($this->tokenExporter->toW3cJson($brief));
    }

    public function tokensCss(Request $request, Project $project, Generation $generation): SymfonyResponse
    {
        Gate::authorize('view', $project);
        $brief = $this->briefPayload($project, $generation);

        return response($this->tokenExporter->toCss($brief), 200, ['Content-Type' => 'text/css; charset=utf-8']);
    }

    public function briefMarkdown(Request $request, Project $project, Generation $generation): SymfonyResponse
    {
        Gate::authorize('view', $project);
        $brief = $this->briefPayload($project, $generation);

        return response($this->tokenExporter->toBriefMarkdown($brief, $project->name), 200, ['Content-Type' => 'text/markdown; charset=utf-8']);
    }

    /**
     * @return array<string, mixed>
     */
    private function briefPayload(Project $project, Generation $generation): array
    {
        abort_unless($generation->project_id === $project->id, 404);

        $target = $generation->kind === GenerationKind::Brief
            ? $generation
            : $generation->parent;

        abort_unless($target !== null, 404);

        $output = is_array($target->output) ? $target->output : [];
        $brief = is_array($output['brief'] ?? null) ? $output['brief'] : [];

        abort_unless($brief !== [], 404, 'No brief tokens on this generation yet.');

        return $brief;
    }
}
