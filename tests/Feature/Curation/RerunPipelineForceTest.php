<?php

declare(strict_types=1);

use App\Enums\Taste\DesignStatus;
use App\Models\Taste\Design;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\DesignEmbedding;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

function makeRerunDesignWithCapture(array $attrs = []): Design
{
    $disk = Storage::disk('taste');
    $design = Design::factory()->processing()->create($attrs);
    $captureId = 'cap-rerun-'.strtolower($design->id);
    $dir = "captures/{$design->id}/{$captureId}";

    $img = imagecreatetruecolor(320, 200);
    $bg = imagecolorallocate($img, 240, 240, 240);
    imagefilledrectangle($img, 0, 0, 319, 199, $bg === false ? 0 : $bg);
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    imagedestroy($img);

    $disk->put("{$dir}/fold.png", $png);
    $disk->put("{$dir}/fold.webp", $png);

    $capture = DesignCapture::query()->create([
        'id' => $captureId,
        'design_id' => $design->id,
        'captured_at' => now(),
        'fold_path' => "{$dir}/fold.webp",
        'firecrawl_meta' => ['fold_png_path' => "{$dir}/fold.png"],
    ]);

    $design->forceFill(['current_capture_id' => $capture->id])->save();

    return $design->fresh();
}

it('does not limit --force reruns by the --status filter', function (): void {
    Storage::fake('taste');

    config([
        'taste.providers.openrouter.key' => 'or-test-key',
        'taste.providers.openrouter.url' => 'https://openrouter.test/api/v1',
        'taste.embeddings.model' => 'google/gemini-embedding-2',
    ]);

    $processing = makeRerunDesignWithCapture(['status' => DesignStatus::Processing]);
    $published = makeRerunDesignWithCapture(['status' => DesignStatus::Published]);

    Http::fake([
        'https://openrouter.test/api/v1/embeddings' => Http::response([
            'model' => 'google/gemini-embedding-2',
            'data' => [['embedding' => [0.5, 0.5, 0.5, 0.5]]],
            'usage' => ['prompt_tokens' => 25, 'total_tokens' => 25, 'cost' => 0.00001],
        ], 200),
    ]);

    // Without --force the status filter still applies (published is skipped).
    $this->artisan('taste:pipeline:rerun', [
        'step' => 'embed',
        '--status' => 'processing',
        '--sync' => true,
    ])->assertExitCode(0);

    expect(DesignEmbedding::query()->where('design_id', $processing->id)->count())->toBe(2)
        ->and(DesignEmbedding::query()->where('design_id', $published->id)->count())->toBe(0);

    // With --force the status filter must not limit the run.
    $this->artisan('taste:pipeline:rerun', [
        'step' => 'embed',
        '--status' => 'processing',
        '--force' => true,
        '--sync' => true,
    ])->assertExitCode(0);

    expect(DesignEmbedding::query()->where('design_id', $published->id)->count())->toBe(2);
});
