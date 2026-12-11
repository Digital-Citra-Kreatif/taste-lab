<?php

declare(strict_types=1);

namespace TasteLab\Admin\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use TasteLab\Ai\Budgets\BudgetGuard;
use TasteLab\Ai\Models\AiCall;

/**
 * Administration -> AI -> AI usage: spend per task, tier, model and day, plus active budgets.
 */
final class TasteAiUsageController
{
    public function __invoke(BudgetGuard $budgets): Response
    {
        $monthStart = now()->startOfMonth();
        $thirtyDaysStart = now()->subDays(29)->startOfDay();

        $dailyRows = AiCall::query()
            ->where('created_at', '>=', $thirtyDaysStart)
            ->get(['created_at', 'cost_usd', 'input_tokens', 'output_tokens', 'success'])
            ->groupBy(fn (AiCall $call): string => $call->created_at->toDateString());

        $days = [];
        for ($i = 29; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $rows = $dailyRows->get($date, collect());
            $days[] = [
                'date' => $date,
                'calls' => $rows->count(),
                'failed' => $rows->where('success', false)->count(),
                'cost_usd' => round((float) $rows->sum('cost_usd'), 6),
                'tokens' => (int) $rows->sum(fn (AiCall $c): int => $c->input_tokens + $c->output_tokens),
            ];
        }

        $monthBase = AiCall::query()->where('created_at', '>=', $monthStart);

        /** @var object{calls: int|string, failed: int|string, uncalibrated: int|string, cost_usd: float|string, input_tokens: int|string, output_tokens: int|string}|null $totals */
        $totals = (clone $monthBase)->selectRaw(
            'COUNT(*) as calls, '
            .'SUM(CASE WHEN success = 0 THEN 1 ELSE 0 END) as failed, '
            .'SUM(CASE WHEN uncalibrated = 1 THEN 1 ELSE 0 END) as uncalibrated, '
            .'COALESCE(SUM(cost_usd), 0) as cost_usd, '
            .'COALESCE(SUM(input_tokens), 0) as input_tokens, '
            .'COALESCE(SUM(output_tokens), 0) as output_tokens'
        )->first();

        $group = static function (string $column) use ($monthBase): array {
            $select = match ($column) {
                'task' => 'task as name, COUNT(*) as calls, SUM(CASE WHEN success = 0 THEN 1 ELSE 0 END) as failed, COALESCE(SUM(cost_usd), 0) as cost_usd, COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens',
                'tier' => 'tier as name, COUNT(*) as calls, SUM(CASE WHEN success = 0 THEN 1 ELSE 0 END) as failed, COALESCE(SUM(cost_usd), 0) as cost_usd, COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens',
                default => 'model as name, COUNT(*) as calls, SUM(CASE WHEN success = 0 THEN 1 ELSE 0 END) as failed, COALESCE(SUM(cost_usd), 0) as cost_usd, COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens',
            };

            return (clone $monthBase)
                ->selectRaw($select)
                ->groupBy($column)
                ->orderByDesc('cost_usd')
                ->orderByDesc('calls')
                ->limit(50)
                ->get()
                ->map(static function (AiCall $row): array {
                    $name = $row->getAttribute('name');

                    return [
                        'name' => is_string($name) && $name !== '' ? $name : '—',
                        'calls' => (int) $row->getAttribute('calls'),
                        'failed' => (int) $row->getAttribute('failed'),
                        'cost_usd' => round((float) $row->getAttribute('cost_usd'), 6),
                        'input_tokens' => (int) $row->getAttribute('input_tokens'),
                        'output_tokens' => (int) $row->getAttribute('output_tokens'),
                    ];
                })
                ->all();
        };

        $byProject = AiCall::query()
            ->createEngine()
            ->whereNotNull('project_id')
            ->where(function (Builder $query): void {
                $query->where('project_id', '!=', '');
            })
            ->selectRaw(
                'project_id as name, '
                .'COUNT(*) as calls, '
                .'SUM(CASE WHEN success = 0 THEN 1 ELSE 0 END) as failed, '
                .'COALESCE(SUM(cost_usd), 0) as cost_usd, '
                .'COALESCE(SUM(input_tokens), 0) as input_tokens, '
                .'COALESCE(SUM(output_tokens), 0) as output_tokens'
            )
            ->groupBy('project_id')
            ->orderByDesc('cost_usd')
            ->limit(25)
            ->get()
            ->map(static fn (AiCall $row): array => [
                'name' => (string) $row->getAttribute('name'),
                'calls' => (int) $row->getAttribute('calls'),
                'failed' => (int) $row->getAttribute('failed'),
                'cost_usd' => round((float) $row->getAttribute('cost_usd'), 6),
                'input_tokens' => (int) $row->getAttribute('input_tokens'),
                'output_tokens' => (int) $row->getAttribute('output_tokens'),
            ])
            ->all();

        return Inertia::render('Taste/Ai/Usage', [
            'title' => 'AI usage',
            'description' => 'Spend and token usage by task, tier, model and day against active budgets.',
            'month' => Carbon::now()->format('F Y'),
            'budgets' => $budgets->summary(),
            'monthSummary' => [
                'calls' => (int) ($totals->calls ?? 0),
                'failed' => (int) ($totals->failed ?? 0),
                'uncalibrated' => (int) ($totals->uncalibrated ?? 0),
                'cost_usd' => round((float) ($totals->cost_usd ?? 0.0), 6),
                'input_tokens' => (int) ($totals->input_tokens ?? 0),
                'output_tokens' => (int) ($totals->output_tokens ?? 0),
            ],
            'days' => $days,
            'byTask' => $group('task'),
            'byTier' => $group('tier'),
            'byModel' => $group('model'),
            'byProject' => $byProject,
        ]);
    }
}
