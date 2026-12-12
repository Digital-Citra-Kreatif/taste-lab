<?php

declare(strict_types=1);

namespace App\Console\Commands\Taste;

use App\Enums\Taste\AttributeKind;
use App\Enums\Taste\AttributeSource;
use App\Enums\Taste\DesignStatus;
use App\Enums\Taste\SourceKind;
use App\Models\Taste\Design;
use App\Models\Taste\DesignAttribute;
use App\Models\Taste\DesignCapture;
use App\Models\Taste\Project;
use App\Models\Taste\Source;
use App\Models\Taste\TaxonomyAttribute;
use App\Models\User;
use App\Services\Taste\PilotPreflight;
use Database\Seeders\SourcesSeeder;
use Database\Seeders\TaxonomyV1Seeder;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use TasteLab\Ai\Fake\FakeDecisionsRunner;
use TasteLab\Ai\Fake\FakeEmbeddingsClient;
use TasteLab\Ai\Fake\FakeTierClient;
use TasteLab\Ai\Logging\AiCallLogger;
use TasteLab\Curation\Services\DescriptionService;
use TasteLab\Curation\Services\EmbeddingService;
use TasteLab\Curation\Services\QualityGateService;
use TasteLab\Curation\Services\SimilarityIndex;
use TasteLab\Curation\Services\TaggingService;

/**
 * Seeds a complete offline demo library for the pilot rehearsal:
 * taxonomy v1, roles, a local admin user, ~120 swipeable designs
 * (real captures from bakeoff/storage when present, plus generated
 * factory-style designs), all described/tagged/embedded/quality-gated
 * by the deterministic fake AI clients, and one demo project.
 *
 * Demo mode only (TASTE_DEMO_MODE / TASTE_FAKE_AI): refuses to run outside
 * demo mode or in production, never touches an existing account, and
 * creates a random-password demo admin that expires. Demo rows are marked
 * with provenance=demo so the pilot preflight can reject them.
 */
final class DemoSeedCommand extends Command
{
    protected $signature = 'taste:demo:seed
        {--designs= : Target number of published designs (default from taste.demo.designs)}
        {--admin-email= : Demo admin email (default from taste.demo.admin_email)}
        {--admin-password= : Deprecated: ignored; a random expiring password is always generated}
        {--admin-name= : Demo admin display name}
        {--project-name=Demo Pilot Project : Name of the demo project}
        {--skip-real-captures : Do not import real captures found on disk}
        {--force : Deprecated: no longer bypasses demo-mode or production refusals}';

    protected $description = 'Seed taxonomy, a local admin, ~120 demo designs (real captures if present + generated) with fake-AI tags/embeddings, and one demo project.';

    /** @var list<array{0: int, 1: int, 2: int}> */
    private const array PALETTES = [
        [247, 242, 234],
        [24, 24, 27],
        [180, 83, 9],
        [30, 58, 95],
        [61, 90, 70],
        [232, 222, 200],
        [88, 28, 35],
        [15, 23, 42],
        [120, 53, 15],
        [236, 229, 220],
    ];

    public function handle(AiCallLogger $logger, SimilarityIndex $similarity): int
    {
        if (app()->environment('production')) {
            $this->error('Refusing to seed demo credentials in production.');

            return self::FAILURE;
        }

        if (! PilotPreflight::demoEnabled()) {
            $this->error('Refusing to seed demo data outside demo mode. Set TASTE_DEMO_MODE=true (and TASTE_FAKE_AI=true) so demo uses its own database, disk and cache, then re-run.');

            return self::FAILURE;
        }

        if ($this->option('admin-password')) {
            $this->warn('The --admin-password option is deprecated and ignored: a random expiring demo password is always generated.');
        }

        $target = (int) ($this->option('designs') ?: config('taste.demo.designs', 120));
        $target = max(12, $target);

        $adminEmail = (string) ($this->option('admin-email') ?: config('taste.demo.admin_email', 'admin@taste-lab.local'));
        $adminName = (string) ($this->option('admin-name') ?: config('taste.demo.admin_name', 'Demo Admin'));
        $projectName = (string) $this->option('project-name');

        // Never touch an existing account: if the demo email is taken, stop
        // before writing anything (no password reset, no role changes).
        if (User::query()->where('email', $adminEmail)->exists()) {
            $this->error(sprintf('Refusing to seed: an account with email [%s] already exists. Demo seeding never modifies existing accounts; choose a different --admin-email or use the demo database.', $adminEmail));

            return self::FAILURE;
        }

        $adminPassword = $this->generateDemoPassword();
        $demoExpiresAt = now()->addHours(max(1, (int) config('taste.demo.admin_expires_hours', 48)));

        $this->info('Seeding taxonomy v1, roles and sources...');
        (new TaxonomyV1Seeder)->run();
        (new SourcesSeeder)->run();
        app(SeedRoles::class)->handle();

        $admin = $this->seedAdmin($adminEmail, $adminPassword, $adminName, $demoExpiresAt);

        $fakeDecisions = new FakeDecisionsRunner($logger);
        $descriptionService = new DescriptionService(new FakeTierClient($logger));
        $taggingService = new TaggingService($fakeDecisions);
        $embeddingService = new EmbeddingService(new FakeEmbeddingsClient($logger), $similarity);
        $qualityGate = new QualityGateService($fakeDecisions, $similarity);

        $realCaptures = (bool) $this->option('skip-real-captures')
            ? []
            : $this->discoverRealCaptures();

        $this->info(sprintf(
            'Found %d real capture(s) on disk; %s will be generated to reach %d designs.',
            count($realCaptures),
            count($realCaptures) >= $target ? 'no factory designs are needed' : 'factory designs',
            $target,
        ));

        $entries = [];

        foreach (array_slice($realCaptures, 0, $target) as $real) {
            $entries[] = $real;
        }

        for ($i = count($entries); $i < $target; $i++) {
            $entries[] = $this->factoryEntry($i);
        }

        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));
        $published = 0;
        $importedReal = 0;

        $bar = $this->output->createProgressBar(count($entries));
        $bar->start();

        foreach ($entries as $index => $entry) {
            try {
                $design = $this->buildDesign(
                    $entry,
                    $disk,
                    $descriptionService,
                    $taggingService,
                    $embeddingService,
                    $qualityGate,
                );

                if ($design->status === DesignStatus::Published) {
                    $published++;
                }

                if (($entry['kind'] ?? null) === 'real') {
                    $importedReal++;
                }
            } catch (\Throwable $e) {
                $this->newLine();
                $this->error(sprintf('Design [%s] failed: %s', $entry['slug'] ?? $index, $e->getMessage()));
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();

        $project = Project::query()->where('name', $projectName)->first() ?? new Project;
        $project->forceFill([
            'name' => $projectName,
            'client_name' => 'Demo client',
            'brief' => "## Goal\nA flagship marketing site for the demo client, rehearsing the full Taste Lab pilot flow.\n\n## Pages\n- Home\n- Work\n- About\n- Contact",
            'industry' => 'agency_studio',
            'owner_id' => $admin->id,
            'provenance' => PilotPreflight::PROVENANCE_DEMO,
        ])->save();

        $this->info(sprintf(
            'Demo seed complete: %d/%d designs published (%d real captures imported).',
            $published,
            count($entries),
            $importedReal,
        ));
        $this->info(sprintf('Demo project: %s [%s]', $project->name, $project->id));
        $this->newLine();
        $this->warn('Local demo credentials (printed once, never use in production):');
        $this->line('  Email:    '.$adminEmail);
        $this->line('  Password: '.$adminPassword);
        $this->line('  Expires:  '.$demoExpiresAt->toDateTimeString());
        $this->line('  URL:      /admin');
        $this->newLine();
        $this->line('Next: keep TASTE_DEMO_MODE=true and TASTE_FAKE_AI=true in .env (demo uses its own database/disk/cache), then run `php artisan serve` and `php artisan queue:work`.');

        return self::SUCCESS;
    }

    private function generateDemoPassword(): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghjkmnpqrstuvwxyz';
        $digits = '23456789';
        $symbols = '!@#$%^&*()-_=+';
        $pick = static fn (string $chars): string => $chars[random_int(0, strlen($chars) - 1)];

        $password = $pick($upper).$pick($lower).$pick($digits).$pick($symbols);
        $all = $upper.$lower.$digits.$symbols;

        for ($i = 0; $i < 24; $i++) {
            $password .= $pick($all);
        }

        return str_shuffle($password);
    }

    private function seedAdmin(string $email, string $password, string $name, Carbon $expiresAt): User
    {
        // Caller has already verified the email is unused; always create a
        // fresh expiring demo account, never reuse or reset an existing one.
        $admin = new User;
        $admin->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'is_demo' => true,
            'demo_expires_at' => $expiresAt,
        ])->save();

        if (! $admin->hasRole('admin')) {
            $admin->assignRole('admin');
        }

        $superAdminRole = (string) config('sunrice-admin.super_admin_role', 'super-admin');

        try {
            if (! $admin->hasRole($superAdminRole)) {
                $admin->assignRole($superAdminRole);
            }
        } catch (RoleDoesNotExist) {
            // Panel may not seed a super-admin role; the admin role is enough locally.
        }

        return $admin;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function discoverRealCaptures(): array
    {
        $entries = [];

        $bakeoffDir = base_path('bakeoff/captures');
        $manifestPath = $bakeoffDir.'/manifest.json';

        if (is_file($manifestPath)) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true);

            if (is_array($manifest) && is_array($manifest['sites'] ?? null)) {
                foreach ($manifest['sites'] as $slug => $site) {
                    if (! is_array($site) || ! is_string($slug)) {
                        continue;
                    }

                    $files = is_array($site['files'] ?? null) ? $site['files'] : [];
                    $foldName = is_string($files['fold_png'] ?? null) ? $files['fold_png'] : null;

                    if ($foldName === null || ! is_file($bakeoffDir.'/'.$foldName)) {
                        continue;
                    }

                    $entries[] = [
                        'kind' => 'real',
                        'slug' => 'bakeoff-'.$slug,
                        'url' => is_string($site['final_url'] ?? null) ? $site['final_url'] : (string) ($site['url'] ?? 'https://'.$slug.'.example.test'),
                        'site_name' => (string) ($site['name'] ?? $slug),
                        'source_name' => is_string($site['gallery_source'] ?? null) ? $site['gallery_source'] : null,
                        'headline_hint' => isset($site['title']) && is_string($site['title']) ? $site['title'] : null,
                        'fold_file' => $bakeoffDir.'/'.$foldName,
                        'full_file' => isset($files['full_webp']) && is_string($files['full_webp']) && is_file($bakeoffDir.'/'.$files['full_webp'])
                            ? $bakeoffDir.'/'.$files['full_webp']
                            : null,
                        'thumb_file' => isset($files['thumb_webp']) && is_string($files['thumb_webp']) && is_file($bakeoffDir.'/'.$files['thumb_webp'])
                            ? $bakeoffDir.'/'.$files['thumb_webp']
                            : null,
                        'html_file' => isset($files['html_gz']) && is_string($files['html_gz']) && is_file($bakeoffDir.'/'.$files['html_gz'])
                            ? $bakeoffDir.'/'.$files['html_gz']
                            : null,
                        'branding_file' => isset($files['branding']) && is_string($files['branding']) && is_file($bakeoffDir.'/'.$files['branding'])
                            ? $bakeoffDir.'/'.$files['branding']
                            : null,
                    ];
                }
            }
        }

        if ($entries !== []) {
            return $entries;
        }

        // Fall back to captures already stored on the taste disk.
        $disk = Storage::disk((string) config('taste.storage.disk', 'taste'));

        foreach ($disk->directories('captures') as $directory) {
            foreach (['fold.png', 'fold.webp', 'fold.jpg'] as $name) {
                $path = $directory.'/'.$name;

                if (! $disk->exists($path)) {
                    continue;
                }

                $slug = basename($directory);
                $entries[] = [
                    'kind' => 'real',
                    'slug' => 'disk-'.$slug,
                    'url' => 'https://demo-capture-'.preg_replace('/[^a-z0-9]+/', '-', strtolower($slug)).'.example.test',
                    'site_name' => 'Captured design '.$slug,
                    'source_name' => null,
                    'headline_hint' => null,
                    'fold_file' => $disk->path($path),
                    'full_file' => $disk->exists($directory.'/full.webp') ? $disk->path($directory.'/full.webp') : null,
                    'thumb_file' => $disk->exists($directory.'/thumb.webp') ? $disk->path($directory.'/thumb.webp') : null,
                    'html_file' => $disk->exists($directory.'/raw.html.gz') ? $disk->path($directory.'/raw.html.gz') : null,
                    'branding_file' => null,
                ];

                break;
            }
        }

        return $entries;
    }

    /**
     * @return array<string, mixed>
     */
    private function factoryEntry(int $index): array
    {
        $number = $index + 1;

        return [
            'kind' => 'factory',
            'slug' => 'demo-design-'.$number,
            'url' => 'https://demo-design-'.$number.'.example.test',
            'site_name' => 'Demo Design '.$number,
            'source_name' => null,
            'headline_hint' => null,
            'seed_index' => $index,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function buildDesign(
        array $entry,
        Filesystem $disk,
        DescriptionService $descriptionService,
        TaggingService $taggingService,
        EmbeddingService $embeddingService,
        QualityGateService $qualityGate,
    ): Design {
        $slug = (string) ($entry['slug'] ?? 'demo');
        $url = Design::normalizeUrl((string) $entry['url']);
        $source = $this->resolveSource(is_string($entry['source_name'] ?? null) ? $entry['source_name'] : null);

        $design = Design::query()
            ->withTrashed()
            ->where('url', $url)
            ->first() ?? new Design(['url' => $url]);

        $design->forceFill([
            'site_name' => (string) ($entry['site_name'] ?? $slug),
            'source_id' => $source->id,
            'source_kind' => SourceKind::Gallery,
            'status' => DesignStatus::Processing,
            'duplicate_of_id' => null,
            'notes' => 'demo-seed:'.$slug,
            'provenance' => PilotPreflight::PROVENANCE_DEMO,
            'deleted_at' => null,
        ]);

        $design->save();

        $capture = $this->buildCapture($design, $entry, $disk);

        $design->forceFill([
            'current_capture_id' => $capture->id,
            'headline_summary' => is_string($entry['headline_hint'] ?? null) ? $entry['headline_hint'] : $design->headline_summary,
        ])->save();

        $design = $descriptionService->describe($design, $capture, force: true);
        $taggingService->tag($design, $capture);
        $this->storeMeasuredAttributes($design, $capture);
        $embeddingService->embed($design, $capture, which: 'all', force: true);
        $qualityGate->evaluate($design, $capture);

        $design->refresh();

        return $design;
    }

    private function resolveSource(?string $name): Source
    {
        if ($name === null || trim($name) === '') {
            $demo = Source::query()->firstOrCreate(
                ['name' => 'Demo captures'],
                ['kind' => SourceKind::Manual, 'config' => ['demo' => true], 'active' => true],
            );

            return $demo;
        }

        $first = trim(explode('/', $name)[0]);

        return Source::query()
            ->where('name', $first)
            ->first()
            ?? Source::query()->firstOrCreate(
                ['name' => $first],
                ['kind' => SourceKind::Gallery, 'config' => ['demo' => true], 'active' => true],
            );
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function buildCapture(Design $design, array $entry, Filesystem $disk): DesignCapture
    {
        $slug = (string) ($entry['slug'] ?? 'demo');
        $baseDir = 'captures/demo/'.$slug;
        $seedIndex = is_int($entry['seed_index'] ?? null) ? $entry['seed_index'] : (abs((int) crc32($slug)) % 1000);

        if (($entry['kind'] ?? null) === 'real' && is_string($entry['fold_file'] ?? null)) {
            $foldPng = $baseDir.'/fold.png';
            $disk->put($foldPng, $this->readFile($entry['fold_file']));

            $fullPath = $baseDir.'/full.png';
            if (is_string($entry['full_file'] ?? null) && is_file($entry['full_file'])) {
                $disk->put($fullPath, $this->readFile($entry['full_file']));
            } else {
                $disk->put($fullPath, $this->readFile($entry['fold_file']));
            }

            $thumbPath = $baseDir.'/thumb.png';
            if (is_string($entry['thumb_file'] ?? null) && is_file($entry['thumb_file'])) {
                $disk->put($thumbPath, $this->readFile($entry['thumb_file']));
            } else {
                $disk->put($thumbPath, $this->readFile($entry['fold_file']));
            }

            $mobilePath = $baseDir.'/mobile.png';
            $disk->put($mobilePath, $this->readFile($entry['fold_file']));

            $htmlPath = null;
            if (is_string($entry['html_file'] ?? null) && is_file($entry['html_file'])) {
                $htmlPath = $baseDir.'/raw.html.gz';
                $disk->put($htmlPath, $this->readFile($entry['html_file']));
            }

            $branding = ['demo' => true];
            if (is_string($entry['branding_file'] ?? null) && is_file($entry['branding_file'])) {
                $decoded = json_decode($this->readFile($entry['branding_file']), true);
                if (is_array($decoded)) {
                    $branding = $decoded;
                }
            }
        } else {
            $palette = self::PALETTES[$seedIndex % count(self::PALETTES)];

            $foldPng = $baseDir.'/fold.png';
            $disk->put($foldPng, $this->compositionPng(960, 600, $palette, $seedIndex));
            $fullPath = $baseDir.'/full.png';
            $disk->put($fullPath, $this->compositionPng(960, 1400, $palette, $seedIndex));
            $mobilePath = $baseDir.'/mobile.png';
            $disk->put($mobilePath, $this->compositionPng(390, 844, $palette, $seedIndex));
            $thumbPath = $baseDir.'/thumb.png';
            $disk->put($thumbPath, $this->compositionPng(480, 300, $palette, $seedIndex));
            $htmlPath = null;
            $branding = [
                'demo' => true,
                'colors' => [
                    ['value' => sprintf('#%02x%02x%02x', $palette[0], $palette[1], $palette[2])],
                ],
                'fonts' => [
                    ['family' => 'Fraunces', 'role' => 'heading'],
                    ['family' => 'Inter', 'role' => 'body'],
                ],
            ];
        }

        $capture = DesignCapture::query()
            ->where('design_id', $design->id)
            ->where('fold_path', $foldPng)
            ->first() ?? new DesignCapture(['design_id' => $design->id]);

        $capture->forceFill([
            'captured_at' => now(),
            'fold_path' => $foldPng,
            'full_path' => str_ends_with($fullPath, '.png') ? $fullPath : $foldPng,
            'mobile_path' => $mobilePath,
            'thumb_path' => $thumbPath,
            'blurhash' => 'L6PZfSi_.AyE_3t7t7R**0o#DgR4',
            'html_path' => $htmlPath,
            'branding' => $branding,
            'measured' => $this->measuredValues($seedIndex),
            'firecrawl_meta' => [
                'demo' => true,
                'fold_png_path' => $foldPng,
                'statusCode' => 200,
            ],
            'full_truncated' => false,
            'provenance' => PilotPreflight::PROVENANCE_DEMO,
        ])->save();

        return $capture;
    }

    /**
     * @return array<string, mixed>
     */
    private function measuredValues(int $seedIndex): array
    {
        $palette = self::PALETTES[$seedIndex % count(self::PALETTES)];
        $lightness = round((0.2126 * $palette[0] + 0.7152 * $palette[1] + 0.0722 * $palette[2]) / 255, 2);
        $variant = ($seedIndex * 37) % 11;

        return [
            'm_palette_size' => 2 + ($variant % 4),
            'm_lightness' => $lightness,
            'm_saturation' => round(0.08 + (($seedIndex * 13) % 60) / 100, 2),
            'm_contrast_ratio' => round(3.5 + (($seedIndex * 7) % 120) / 10, 1),
            'm_font_count' => 1 + ($variant % 3),
            'm_serif_share' => [0.0, 0.5, 1.0][$seedIndex % 3],
            'm_type_ratio' => round(2.0 + (($seedIndex * 11) % 44) / 10, 1),
            'm_page_length' => 2800 + (($seedIndex * 211) % 5600),
            'm_section_count' => 4 + ($variant % 8),
            'm_image_share' => round(0.15 + (($seedIndex * 17) % 60) / 100, 2),
            'm_motion_libs' => [0, 1, 9][$seedIndex % 3],
        ];
    }

    private function storeMeasuredAttributes(Design $design, DesignCapture $capture): void
    {
        $measured = is_array($capture->measured) ? $capture->measured : [];
        $attributes = TaxonomyAttribute::query()
            ->forVersion(1)
            ->where('kind', AttributeKind::Measured->value)
            ->get();

        foreach ($attributes as $attribute) {
            $raw = $measured[$attribute->key] ?? 0;

            DesignAttribute::query()->updateOrCreate(
                [
                    'design_id' => $design->id,
                    'attribute_key' => $attribute->key,
                    'taxonomy_version' => 1,
                    'source' => AttributeSource::Measured->value,
                ],
                [
                    'capture_id' => $capture->id,
                    'distribution' => null,
                    'value' => is_scalar($raw) ? (string) $raw : '0',
                    'confidence' => 1.0,
                    'model' => null,
                ],
            );
        }
    }

    private function readFile(string $path): string
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException(sprintf('Cannot read demo capture file [%s].', $path));
        }

        return $contents;
    }

    /**
     * Draws a varied, abstract website-fold composition (header, headline
     * bars, media blocks, text lines) whose palette/layout depend on the seed.
     *
     * @param  array{0: int, 1: int, 2: int}  $palette
     */
    private function compositionPng(int $width, int $height, array $palette, int $seedIndex): string
    {
        $img = imagecreatetruecolor(max(1, $width), max(1, $height));

        if ($img === false) {
            throw new RuntimeException('GD could not allocate a demo screenshot canvas.');
        }

        // Deterministic per-design PRNG: every design gets a distinct
        // composition (palette and layout cycle, positions/sizes do not),
        // otherwise identical screenshots would dedupe against each other.
        $prngState = ($seedIndex * 7919) + 13;
        $rand01 = static function () use (&$prngState): float {
            $prngState = ($prngState * 1103515245 + 12345) % 2147483648;

            return $prngState / 2147483648.0;
        };
        $clamp255 = static fn (int $v): int => max(0, min(255, $v));

        [$rawR, $rawG, $rawB] = $palette;
        $r = $clamp255($rawR + (int) (($rand01() * 60) - 30));
        $g = $clamp255($rawG + (int) (($rand01() * 60) - 30));
        $b = $clamp255($rawB + (int) (($rand01() * 60) - 30));
        $bg = imagecolorallocate($img, $r, $g, $b);
        $ink = imagecolorallocate($img, 255 - $r, 255 - $g, 255 - $b);
        $mid = imagecolorallocate($img, $clamp255((int) (127 + (($rand01() * 80) - 40))), (int) (($g + 180) / 2), (int) (($b + 120) / 2));
        $paper = imagecolorallocate($img, 247, 242, 234);

        imagefill($img, 0, 0, $bg === false ? 0 : $bg);

        $fill = static function (int $x, int $y, int $w, int $h, int $color) use ($img): void {
            imagefilledrectangle($img, $x, $y, $x + max(1, $w), $y + max(1, $h), $color);
        };

        $layout = $seedIndex % 5;
        $margin = (int) ($width * 0.06);
        $usable = $width - ($margin * 2);

        // Header band + nav dots.
        $fill($margin, (int) ($height * 0.04), (int) ($usable * 0.18), (int) ($height * 0.03), $ink === false ? 0xFFFFFF : $ink);
        for ($i = 0; $i < 4; $i++) {
            $fill($margin + (int) ($usable * (0.55 + ($i * 0.11))), (int) ($height * 0.045), (int) ($usable * 0.07), (int) ($height * 0.018), $mid === false ? 0x888888 : $mid);
        }

        // Headline bars (two lines, width/position vary per design).
        $headlineWidth = 0.45 + ($rand01() * 0.45);
        $headlineY = 0.13 + ($rand01() * 0.08);
        $fill($margin, (int) ($height * $headlineY), (int) ($usable * $headlineWidth), (int) ($height * (0.04 + ($rand01() * 0.03))), $paper === false ? 0xFFFFFF : $paper);
        $fill($margin, (int) ($height * ($headlineY + 0.075)), (int) ($usable * $headlineWidth * (0.5 + ($rand01() * 0.4))), (int) ($height * 0.055), $paper === false ? 0xFFFFFF : $paper);

        // Body copy lines.
        $copyY = $headlineY + 0.17;
        for ($i = 0; $i < 3; $i++) {
            $fill($margin, (int) ($height * ($copyY + ($i * 0.03))), (int) ($usable * (0.45 + ($rand01() * 0.35))), (int) ($height * 0.014), $mid === false ? 0x888888 : $mid);
        }

        // Media block(s) depending on layout, sized/positioned per design.
        $mediaY = $copyY + 0.12 + ($rand01() * 0.05);
        $mediaH = 0.3 + ($rand01() * 0.25);
        if ($layout === 0) {
            $fill($margin, (int) ($height * $mediaY), $usable, (int) ($height * $mediaH), $mid === false ? 0x888888 : $mid);
        } elseif ($layout === 1) {
            foreach ([0.0, 0.26, 0.52, 0.78] as $offset) {
                $fill($margin + (int) ($usable * $offset), (int) ($height * $mediaY), (int) ($usable * (0.16 + ($rand01() * 0.07))), (int) ($height * $mediaH), $mid === false ? 0x888888 : $mid);
            }
        } elseif ($layout === 2) {
            $split = 0.45 + ($rand01() * 0.25);
            $fill($margin, (int) ($height * $mediaY), (int) ($usable * $split), (int) ($height * $mediaH), $mid === false ? 0x888888 : $mid);
            $fill($margin + (int) ($usable * ($split + 0.05)), (int) ($height * $mediaY), (int) ($usable * (0.95 - $split)), (int) ($height * $mediaH), $paper === false ? 0xFFFFFF : $paper);
        } elseif ($layout === 3) {
            $rowH = $mediaH / 2;
            $fill($margin, (int) ($height * $mediaY), (int) ($usable * 0.34), (int) ($height * $rowH), $mid === false ? 0x888888 : $mid);
            $fill($margin + (int) ($usable * 0.38), (int) ($height * $mediaY), (int) ($usable * 0.28), (int) ($height * $rowH), $mid === false ? 0x888888 : $mid);
            $fill($margin + (int) ($usable * 0.7), (int) ($height * $mediaY), (int) ($usable * 0.3), (int) ($height * $rowH), $paper === false ? 0xFFFFFF : $paper);
            $fill($margin, (int) ($height * ($mediaY + $rowH + 0.04)), $usable, (int) ($height * ($rowH * 0.8)), $mid === false ? 0x888888 : $mid);
        } else {
            $inset = 0.1 + ($rand01() * 0.2);
            $fill($margin + (int) ($usable * $inset), (int) ($height * $mediaY), (int) ($usable * (0.95 - ($inset * 2))), (int) ($height * $mediaH), $mid === false ? 0x888888 : $mid);
        }

        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }
}
