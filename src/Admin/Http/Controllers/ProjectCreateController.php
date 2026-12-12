<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use App\Enums\Taste\GenerationKind;
use App\Jobs\Taste\RecordGenerationFeedbackJob;
use App\Jobs\Taste\RunCreateJob;
use App\Models\Taste\Generation;
use App\Models\Taste\Project;
use App\Models\User;
use App\Services\Taste\Create\CreateRunService;
use App\Services\Taste\Create\HtmlDirectionValidator;
use App\Services\Taste\Create\LocalCreateDisk;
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
        private readonly CreateRunService $createRuns,
        private readonly HtmlDirectionValidator $htmlValidator,
    ) {}

    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Taste/Projects/CreateRuns', CreatePresenter::pageProps($project, $user));
    }

    public function store(StartCreateRunRequest $request, Project $project): JsonResponse|RedirectResponse
    {
        Gate::authorize('view', $project);

        abort_unless($request->user()?->can(Permissions::CREATE_RUN) === true, 403);

        LocalCreateDisk::assertLocal();

        $profile = $project->confirmedProfile;

        if ($profile === null) {
            return back()->withErrors(['profile' => 'Create requires a confirmed taste profile. Confirm the profile on the review board first.']);
        }

        $user = $request->user();

        $options = ['generate_images' => $this->imagesEnabled() && (bool) $request->boolean('generate_images')];

        // Persist the idempotent pending run first so a double submit
        // returns the same row (and dispatches no second paid job), and
        // so the review sheet can poll this run by id immediately.
        [$run, $created] = $this->createRuns->createPendingRun($project, $profile, (int) $user->getKey(), $options);

        if ($created) {
            RunCreateJob::dispatch($project->id, $profile->id, $options, $run->id);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $run->id,
                'run_id' => $run->id,
                'status' => $run->status->value,
                'deduplicated' => ! $created,
            ], 202);
        }

        return back()
            ->with('success', $created ? 'Create run queued. Progress will appear here.' : 'A Create run for this profile is already in progress; showing that run.')
            ->with('create_run_id', $run->id);
    }

    public function status(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        $runId = $request->query('run_id');

        if (is_string($runId) && $runId !== '') {
            $run = Generation::query()
                ->where('project_id', $project->id)
                ->where('kind', GenerationKind::Brief->value)
                ->find($runId);

            abort_unless($run !== null, 404);

            return response()->json($this->statusPayload($run));
        }

        $latest = Generation::query()
            ->where('project_id', $project->id)
            ->where('kind', GenerationKind::Brief->value)
            ->orderByDesc('created_at')
            ->first();

        if ($latest === null) {
            return response()->json(['status' => 'idle', 'progress' => null]);
        }

        return response()->json($this->statusPayload($latest));
    }

    public function statusByRun(Request $request, Project $project, Generation $run): JsonResponse
    {
        Gate::authorize('view', $project);
        abort_unless($run->project_id === $project->id && $run->kind === GenerationKind::Brief, 404);

        return response()->json($this->statusPayload($run));
    }

    /**
     * Record a reviewer's decision for a flagged/incomplete/failed clone
     * check. An approved decision (with who/when/note) unblocks ZIP
     * export; any other status stays blocked until then.
     */
    public function cloneReview(Request $request, Project $project, Generation $generation): JsonResponse|RedirectResponse
    {
        Gate::authorize('view', $project);
        abort_unless($generation->project_id === $project->id, 404);
        abort_unless($generation->kind === GenerationKind::Direction, 404);
        abort_unless($request->user()?->can(Permissions::CREATE_RUN) === true, 403);

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'note' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $clone = is_array($generation->clone_check) ? $generation->clone_check : [];
        $clone['status'] ??= 'incomplete';
        $clone['passed'] ??= false;
        $clone['review'] = [
            'decision' => $validated['decision'],
            'reviewer_id' => (int) $request->user()->getKey(),
            'reviewer_name' => (string) $request->user()->getAttribute('name'),
            'reviewed_at' => now()->toIso8601String(),
            'note' => $validated['note'],
        ];

        $generation->forceFill(['clone_check' => $clone])->save();

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $generation->id,
                'clone_status' => $clone['status'],
                'review' => $clone['review'],
            ]);
        }

        return back()->with('success', 'Clone-check review recorded.');
    }

    /**
     * @return array<string, mixed>
     */
    private function statusPayload(Generation $run): array
    {
        $output = is_array($run->output) ? $run->output : [];

        return [
            'id' => $run->id,
            'run_id' => $run->id,
            'status' => $run->status->value,
            'progress' => is_array($output['progress'] ?? null) ? $output['progress'] : null,
            'error' => $run->error,
        ];
    }

    private function imagesEnabled(): bool
    {
        return (bool) config('taste.create.images_enabled', false);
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

        $diskName = LocalCreateDisk::assertLocal();
        $screenshots = is_array($generation->screenshots) ? $generation->screenshots : [];
        $relative = $screenshots[$variant] ?? null;
        $disk = Storage::disk($diskName);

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
        $disk = Storage::disk(LocalCreateDisk::assertLocal());

        if (! is_string($relative) || ! $disk->exists($relative)) {
            abort(404, 'Image not found.');
        }

        return response()->file($disk->path($relative), ['Content-Type' => (string) ($output['mime'] ?? 'image/png')]);
    }

    public function html(Request $request, Project $project, Generation $generation): SymfonyResponse
    {
        Gate::authorize('view', $project);
        abort_unless($generation->project_id === $project->id, 404);

        $disk = Storage::disk(LocalCreateDisk::assertLocal());

        if ($generation->html_path === null || ! $disk->exists($generation->html_path)) {
            abort(404, 'HTML not found.');
        }

        $html = (string) $disk->get($generation->html_path);
        $errors = $this->htmlValidator->validate($html);

        if ($errors !== []) {
            abort(422, 'Stored direction HTML failed static validation and will not be served: '.implode(' | ', $errors));
        }

        // Served only into the review sheet's sandboxed iframe (no
        // allow-scripts / allow-same-origin) and fenced by this CSP if
        // it is ever opened directly.
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-src 'none'; frame-ancestors 'self'; style-src 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' data: blob:; font-src 'self' data:; connect-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function exportZip(Request $request, Project $project, Generation $generation): BinaryFileResponse|SymfonyResponse
    {
        Gate::authorize('view', $project);
        abort_unless($generation->project_id === $project->id, 404);
        abort_unless($generation->kind === GenerationKind::Direction, 404);

        $disk = Storage::disk(LocalCreateDisk::assertLocal());

        $clone = is_array($generation->clone_check) ? $generation->clone_check : [];
        $reviewApproved = (($clone['review']['decision'] ?? null) === 'approved');
        $reviewRejected = (($clone['review']['decision'] ?? null) === 'rejected');
        $cloneStatus = $clone['status'] ?? null;

        if ($reviewRejected || ($cloneStatus !== 'passed' && ! $reviewApproved)) {
            abort(403, 'ZIP export is blocked until a reviewer records a decision for this clone check (status: '.($cloneStatus ?? 'missing').').');
        }

        $sanitizedHtml = null;

        if ($generation->html_path !== null && $disk->exists($generation->html_path)) {
            $sanitizedHtml = (string) $disk->get($generation->html_path);
            $errors = $this->htmlValidator->validate($sanitizedHtml);

            if ($errors !== []) {
                abort(422, 'Stored direction HTML failed static validation and will not be exported: '.implode(' | ', $errors));
            }
        }

        $zipPath = sys_get_temp_dir().'/taste-direction-'.$generation->id.'-'.uniqid().'.zip';
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Could not create ZIP.');
        }

        if ($sanitizedHtml !== null) {
            $zip->addFromString('index.html', $sanitizedHtml);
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

            // Only assets actually referenced by the exported markup are
            // packaged; orphan generated images must not imply they were
            // used by the direction.
            $referenced = $sanitizedHtml !== null && is_string($relative)
                && (str_contains($sanitizedHtml, $relative) || str_contains($sanitizedHtml, basename($relative)));

            if ($referenced && $disk->exists($relative)) {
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
