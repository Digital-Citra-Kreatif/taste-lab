<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use TasteLab\Ai\Models\AiCall;

/**
 * Administration -> AI -> AI call log: filterable table of all AI call attempts.
 */
final class TasteAiCallsController
{
    public function index(Request $request): Response
    {
        /** @var array{task?: string|null, tier?: string|null, model?: string|null, provider?: string|null, status?: string|null, search?: string|null, from?: string|null, to?: string|null} $filters */
        $filters = $request->validate([
            'task' => ['nullable', 'string', 'max:64'],
            'tier' => ['nullable', 'string', 'max:32'],
            'model' => ['nullable', 'string', 'max:160'],
            'provider' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'in:success,failed,uncalibrated'],
            'search' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = AiCall::query()
            ->when($filters['task'] ?? null, fn (Builder $q, string $task) => $q->where('task', $task))
            ->when($filters['tier'] ?? null, fn (Builder $q, string $tier) => $q->where('tier', $tier))
            ->when($filters['model'] ?? null, fn (Builder $q, string $model) => $q->where('model', $model))
            ->when($filters['provider'] ?? null, fn (Builder $q, string $provider) => $q->where('provider', $provider))
            ->when($filters['status'] ?? null, function (Builder $q, string $status): void {
                match ($status) {
                    'success' => $q->where('success', true),
                    'failed' => $q->where('success', false),
                    'uncalibrated' => $q->where('uncalibrated', true),
                    default => null,
                };
            })
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->where('created_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->where('created_at', '<=', $to.' 23:59:59'))
            ->when($filters['search'] ?? null, function (Builder $q, string $search): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $q->where(function (Builder $w) use ($like): void {
                    $w->where('task', 'like', $like)
                        ->orWhere('model', 'like', $like)
                        ->orWhere('error_message', 'like', $like)
                        ->orWhere('project_id', 'like', $like)
                        ->orWhere('related_id', 'like', $like)
                        ->orWhere('prompt_body', 'like', $like);
                });
            });

        $page = $query->latest('created_at')->latest('id')->paginate(50)->withQueryString();

        return Inertia::render('Taste/Ai/Calls', [
            'title' => 'AI call log',
            'description' => 'Every AI attempt across model tiers, Decisions API, and embeddings.',
            'filters' => array_filter($filters, static fn (?string $v): bool => $v !== null && $v !== ''),
            'calls' => [
                'data' => collect($page->items())->map(static fn (AiCall $call): array => [
                    'id' => $call->id,
                    'task' => $call->task,
                    'scope' => $call->scope,
                    'tier' => $call->tier,
                    'provider' => $call->provider,
                    'model' => $call->model,
                    'attempt' => $call->attempt,
                    'success' => $call->success,
                    'status_code' => $call->status_code,
                    'error_class' => $call->error_class !== null ? class_basename($call->error_class) : null,
                    'error_message' => $call->error_message !== null ? Str::limit($call->error_message, 140) : null,
                    'input_tokens' => $call->input_tokens,
                    'output_tokens' => $call->output_tokens,
                    'cost_usd' => $call->cost_usd,
                    'latency_ms' => $call->latency_ms,
                    'project_id' => $call->project_id,
                    'uncalibrated' => $call->uncalibrated,
                    'created_at' => $call->created_at->toIso8601String(),
                ])->all(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
            'options' => [
                'tasks' => AiCall::query()->distinct()->orderBy('task')->limit(100)->pluck('task')->all(),
                'tiers' => AiCall::query()->distinct()->orderBy('tier')->limit(50)->pluck('tier')->all(),
                'models' => AiCall::query()->distinct()->orderBy('model')->limit(100)->pluck('model')->all(),
                'providers' => AiCall::query()->distinct()->orderBy('provider')->limit(50)->pluck('provider')->all(),
            ],
            'storePrompts' => (bool) config('taste.ai.store_prompts', false),
            'retentionDays' => (int) config('taste.ai.prompt_retention_days', 14),
        ]);
    }

    public function show(AiCall $aiCall): JsonResponse
    {
        return response()->json([
            'id' => $aiCall->id,
            'task' => $aiCall->task,
            'scope' => $aiCall->scope,
            'tier' => $aiCall->tier,
            'provider' => $aiCall->provider,
            'model' => $aiCall->model,
            'attempt' => $aiCall->attempt,
            'success' => $aiCall->success,
            'status_code' => $aiCall->status_code,
            'error_class' => $aiCall->error_class,
            'error_message' => $aiCall->error_message,
            'input_tokens' => $aiCall->input_tokens,
            'output_tokens' => $aiCall->output_tokens,
            'cached_tokens' => $aiCall->cached_tokens,
            'cost_usd' => $aiCall->cost_usd,
            'latency_ms' => $aiCall->latency_ms,
            'related_type' => $aiCall->related_type,
            'related_id' => $aiCall->related_id,
            'project_id' => $aiCall->project_id,
            'uncalibrated' => $aiCall->uncalibrated,
            'prompt_body' => $aiCall->prompt_body,
            'response_body' => $aiCall->response_body,
            'meta' => $aiCall->meta,
            'created_at' => $aiCall->created_at->toIso8601String(),
        ]);
    }
}
