<?php

declare(strict_types=1);

namespace App\Console\Commands\Taste;

use App\Models\Taste\Design;
use App\Models\Taste\EvaluationSession;
use App\Services\Taste\EvaluateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Measures next-round latency (the EvaluateService::next boundary that
 * builds a fresh round) over repeated runs against the current library
 * and reports p50/p95. Intended for a production-size library
 * (3,000+ published designs); warns when the library is smaller.
 */
final class BenchmarkNextRoundCommand extends Command
{
    protected $signature = 'taste:benchmark:next-round {--runs=10 : Timed runs} {--designs=3000 : Expected library size to warn below}';

    protected $description = 'Report p50/p95 next-round build time against the published library';

    public function handle(EvaluateService $evaluate): int
    {
        $runs = max(1, (int) $this->option('runs'));
        $expected = max(1, (int) $this->option('designs'));

        $published = Design::query()->published()->count();
        if ($published < $expected) {
            $this->warn("Published library has {$published} designs (expected {$expected}+ for a production-size benchmark).");
        }

        $session = EvaluationSession::query()
            ->where('status', 'running')
            ->orderByDesc('created_at')
            ->first();

        if ($session === null) {
            $this->error('No running evaluation session to benchmark against. Start one first.');

            return self::FAILURE;
        }

        Cache::flush();

        $samples = [];
        for ($i = 0; $i < $runs; $i++) {
            $started = microtime(true);
            $evaluate->next($session);
            $samples[] = (microtime(true) - $started) * 1000.0;
        }

        sort($samples);
        $p50 = self::percentile($samples, 0.50);
        $p95 = self::percentile($samples, 0.95);

        $this->table(
            ['published_designs', 'runs', 'p50_ms', 'p95_ms', 'max_ms', 'session_id'],
            [[
                $published,
                $runs,
                sprintf('%.1f', $p50),
                sprintf('%.1f', $p95),
                sprintf('%.1f', $samples[count($samples) - 1] ?? 0.0),
                $session->id,
            ]],
        );

        return self::SUCCESS;
    }

    /**
     * @param  list<float>  $sorted
     */
    private static function percentile(array $sorted, float $q): float
    {
        if ($sorted === []) {
            return 0.0;
        }

        $pos = $q * (count($sorted) - 1);
        $low = (int) floor($pos);
        $high = (int) ceil($pos);
        $frac = $pos - $low;

        return $sorted[$low] * (1.0 - $frac) + $sorted[$high] * $frac;
    }
}
