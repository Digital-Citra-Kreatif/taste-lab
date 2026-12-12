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

    /**
     * Demo website archetypes: each generated capture is a plausible,
     * varied website fold (real headline copy, navigation, imagery
     * blocks, cards) in the layout/voice of an archetype, so swipe
     * rehearsals exercise real visual judgement instead of grey
     * wireframe bars. Colours are [r,g,b] with an explicitly readable
     * ink-on-background pairing per archetype.
     *
     * @var list<array{layout: string, brands: list<string>, bg: array{0: int, 1: int, 2: int}, surface: array{0: int, 1: int, 2: int}, ink: array{0: int, 1: int, 2: int}, muted: array{0: int, 1: int, 2: int}, accent: array{0: int, 1: int, 2: int}, accent2: array{0: int, 1: int, 2: int}, serif: bool, dark: bool}>
     */
    private const array ARCHETYPES = [
        [
            'layout' => 'editorial',
            'brands' => ['Fieldnotes', 'Atelier Nord', 'The Morning Post'],
            'bg' => [246, 241, 231], 'surface' => [255, 253, 248], 'ink' => [33, 26, 19],
            'muted' => [111, 98, 87], 'accent' => [176, 80, 42], 'accent2' => [217, 164, 65],
            'serif' => true, 'dark' => false,
        ],
        [
            'layout' => 'dark-bento',
            'brands' => ['Pulseboard', 'Hexlab', 'Mono&Co'],
            'bg' => [20, 22, 29], 'surface' => [30, 34, 48], 'ink' => [242, 243, 245],
            'muted' => [154, 163, 178], 'accent' => [163, 230, 53], 'accent2' => [129, 140, 248],
            'serif' => false, 'dark' => true,
        ],
        [
            'layout' => 'photo-hero',
            'brands' => ['Trailhead', 'Summit Supply', 'Wander'],
            'bg' => [243, 239, 230], 'surface' => [255, 255, 255], 'ink' => [23, 33, 28],
            'muted' => [95, 109, 100], 'accent' => [47, 107, 79], 'accent2' => [232, 176, 75],
            'serif' => false, 'dark' => false,
        ],
        [
            'layout' => 'swiss',
            'brands' => ['Bureau Zurich', 'Grid & Sons', 'Index'],
            'bg' => [255, 255, 255], 'surface' => [244, 244, 240], 'ink' => [17, 17, 17],
            'muted' => [90, 90, 90], 'accent' => [227, 6, 19], 'accent2' => [17, 17, 17],
            'serif' => false, 'dark' => false,
        ],
        [
            'layout' => 'commerce',
            'brands' => ['Kiln & Co', 'Hollis Goods', 'Marlo'],
            'bg' => [250, 246, 239], 'surface' => [255, 255, 255], 'ink' => [43, 33, 24],
            'muted' => [133, 119, 104], 'accent' => [124, 74, 45], 'accent2' => [217, 199, 167],
            'serif' => true, 'dark' => false,
        ],
        [
            'layout' => 'saas',
            'brands' => ['Relayflow', 'Datary', 'Northloop'],
            'bg' => [238, 241, 246], 'surface' => [255, 255, 255], 'ink' => [22, 32, 46],
            'muted' => [93, 107, 125], 'accent' => [37, 99, 235], 'accent2' => [6, 182, 212],
            'serif' => false, 'dark' => false,
        ],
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
            $archetype = $this->archetypeFor($seedIndex);
            $toHex = static fn (array $rgb): string => sprintf('#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2]);

            $foldPng = $baseDir.'/fold.png';
            $disk->put($foldPng, $this->compositionPng(960, 600, $seedIndex));
            $fullPath = $baseDir.'/full.png';
            $disk->put($fullPath, $this->compositionPng(960, 1400, $seedIndex));
            $mobilePath = $baseDir.'/mobile.png';
            $disk->put($mobilePath, $this->compositionPng(390, 844, $seedIndex));
            $thumbPath = $baseDir.'/thumb.png';
            $disk->put($thumbPath, $this->compositionPng(480, 300, $seedIndex));
            $htmlPath = null;
            $branding = [
                'demo' => true,
                'colors' => [
                    ['value' => $toHex($archetype['bg']), 'role' => 'background'],
                    ['value' => $toHex($archetype['ink']), 'role' => 'text'],
                    ['value' => $toHex($archetype['accent']), 'role' => 'accent'],
                    ['value' => $toHex($archetype['muted']), 'role' => 'muted'],
                    'background' => $toHex($archetype['bg']),
                    'primary' => $toHex($archetype['ink']),
                    'accent' => $toHex($archetype['accent']),
                ],
                'fonts' => $archetype['serif'] ? [
                    ['family' => 'Fraunces', 'role' => 'heading'],
                    ['family' => 'Inter', 'role' => 'body'],
                ] : [
                    ['family' => 'Inter', 'role' => 'heading'],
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
        $bg = $this->archetypeFor($seedIndex)['bg'];
        $lightness = round((0.2126 * $bg[0] + 0.7152 * $bg[1] + 0.0722 * $bg[2]) / 255, 2);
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
     * @return array{layout: string, brands: list<string>, bg: array{0: int, 1: int, 2: int}, surface: array{0: int, 1: int, 2: int}, ink: array{0: int, 1: int, 2: int}, muted: array{0: int, 1: int, 2: int}, accent: array{0: int, 1: int, 2: int}, accent2: array{0: int, 1: int, 2: int}, serif: bool, dark: bool}
     */
    private function archetypeFor(int $seedIndex): array
    {
        return self::ARCHETYPES[abs($seedIndex) % count(self::ARCHETYPES)];
    }

    private function demoFontPath(string $role): ?string
    {
        static $cache = [];

        if (array_key_exists($role, $cache)) {
            return $cache[$role];
        }

        $files = [
            'sans' => 'DejaVuSans.ttf',
            'sans-bold' => 'DejaVuSans-Bold.ttf',
            'serif' => 'DejaVuSerif.ttf',
            'serif-bold' => 'DejaVuSerif-Bold.ttf',
        ][$role] ?? 'DejaVuSans.ttf';

        $systemNames = match ($role) {
            'sans-bold' => ['DejaVuSans-Bold.ttf', 'LiberationSans-Bold.ttf'],
            'serif' => ['DejaVuSerif.ttf', 'LiberationSerif-Regular.ttf'],
            'serif-bold' => ['DejaVuSerif-Bold.ttf', 'LiberationSerif-Bold.ttf'],
            default => ['DejaVuSans.ttf', 'LiberationSans-Regular.ttf'],
        };

        $candidates = [base_path('resources/fonts/demo/'.$files)];
        foreach ($systemNames as $name) {
            $candidates[] = '/usr/share/fonts/truetype/dejavu/'.$name;
            $candidates[] = '/usr/share/fonts/truetype/liberation/'.$name;
        }
        $candidates[] = 'C:/Windows/Fonts/arial.ttf';

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $cache[$role] = $candidate;

                return $candidate;
            }
        }

        $cache[$role] = null;

        return null;
    }

    /**
     * Draws a plausible, varied website page for the demo library:
     * navigation with a wordmark, a real-copy headline and CTAs, an
     * imagery block (gradient scene), cards/stats and a footer, in one
     * of six archetype layouts chosen by the seed. Coordinates are in
     * design units (960-wide landscape canvas; a 390-wide portrait
     * canvas for mobile captures) scaled to the requested raster size.
     */
    private function compositionPng(int $width, int $height, int $seedIndex): string
    {
        $arch = $this->archetypeFor($seedIndex);
        $layout = $arch['layout'];
        $variant = intdiv(abs($seedIndex), count(self::ARCHETYPES));
        $brand = $arch['brands'][$variant % count($arch['brands'])];

        $headlines = [
            'editorial' => [
                'Stories set in type, read on screens.',
                'Slow journalism for a fast-moving feed.',
                'The quiet craft of the printed page.',
            ],
            'dark-bento' => [
                'Systems for fast-moving product teams.',
                'Every metric that matters, one calm board.',
                'Ship faster with less dashboard theatre.',
            ],
            'photo-hero' => [
                'Go further, carry less.',
                'Built for the long way up.',
                'Chase the light, pack light.',
            ],
            'swiss' => [
                'Order is a design decision.',
                'Grid systems for honest communication.',
                'Less, but better arranged.',
            ],
            'commerce' => [
                'Objects made slowly, in small batches.',
                'Stoneware for everyday rituals.',
                'Furniture that earns its place.',
            ],
            'saas' => [
                'Analytics your whole team actually reads.',
                'Clarity for revenue, without the spreadsheet.',
                'Turn raw events into a clear story.',
            ],
        ][$layout];
        $headline = $headlines[$variant % count($headlines)];

        $kickers = [
            'editorial' => ['Essays & interviews', 'Print, quarterly', 'From the studio'],
            'dark-bento' => ['Product analytics', 'Telemetry & insight', 'Live in <1s'],
            'photo-hero' => ['New season collection', 'Expedition tested', 'Since 2016'],
            'swiss' => ['Design principles', 'Est. Zurich 1962', 'Issue 04 — Structure'],
            'commerce' => ['Autumn batch now open', 'Handmade in our Lisbon workshop', 'Small-batch release'],
            'saas' => ['Product analytics', 'For growing teams', 'New: weekly digests'],
        ][$layout];
        $kicker = $kickers[$variant % count($kickers)];

        $subs = [
            'A short, honest introduction to what we make, who it is for, and why it is made the way it is — no noise, just the essentials.',
            'Thoughtful copy that explains the offer in two sentences, names the audience, and invites one clear next step.',
            'Designed with restraint: generous margins, a calm type scale, and imagery that earns its place on the page.',
        ];
        $sub = $subs[($variant + 1) % count($subs)];

        $cardSets = [
            [
                ['The return of the long read', 'Readers linger when the editing is brave and the margins are generous.'],
                ['Studio visit: paper first', 'Inside the workshop where every layout starts as a pencil sketch.'],
                ['Collections, catalogued', 'An index of back issues, prints and ephemera from the archive.'],
            ],
            [
                ['Field notes from the road', 'Three days walking the ridge line with a notebook and a film camera.'],
                ['Materials we trust', 'Waxed canvas, vegetable-tanned leather and hardware rated for a decade.'],
                ['Repairs for life', 'Send anything back and we will mend it in the workshop, free forever.'],
            ],
            [
                ['Workshops & open studios', 'Monthly evenings on type, binding and letterpress — all welcome.'],
                ['The seasonal index', 'A numbered guide to this season\'s prints, objects and readings.'],
                ['Letters to subscribers', 'Notes on process, new work and the occasional mixtape from the studio.'],
            ],
        ];

        $portrait = $height > $width;
        $designW = $portrait ? (float) $width : 960.0;
        $scale = $width / $designW;
        $designH = $height / $scale;
        $wide = $designW >= 700.0;
        $margin = $designW * 0.0625;
        $contentW = $designW - ($margin * 2);

        $img = imagecreatetruecolor(max(1, $width), max(1, $height));

        if ($img === false) {
            throw new RuntimeException('GD could not allocate a demo screenshot canvas.');
        }

        // Deterministic per-design PRNG: positions, gradient hues and
        // shape details vary per design so no two captures are alike.
        $prngState = (abs($seedIndex) * 7919) + 13;
        $rand01 = static function () use (&$prngState): float {
            $prngState = ($prngState * 1103515245 + 12345) % 2147483648;

            return $prngState / 2147483648.0;
        };

        $clamp255 = static fn (int $v): int => max(0, min(255, $v));
        $px = static fn (float $units): int => (int) round($units * $scale);

        $shade = static function (array $rgb, float $towardBlack) use ($clamp255): array {
            return [
                $clamp255((int) round($rgb[0] * (1 - $towardBlack))),
                $clamp255((int) round($rgb[1] * (1 - $towardBlack))),
                $clamp255((int) round($rgb[2] * (1 - $towardBlack))),
            ];
        };
        $tint = static function (array $rgb, float $towardWhite) use ($clamp255): array {
            return [
                $clamp255((int) round($rgb[0] + ((255 - $rgb[0]) * $towardWhite))),
                $clamp255((int) round($rgb[1] + ((255 - $rgb[1]) * $towardWhite))),
                $clamp255((int) round($rgb[2] + ((255 - $rgb[2]) * $towardWhite))),
            ];
        };
        $color = static function (array $rgb) use ($img): int {
            $c = imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]);

            return $c === false ? 0xFFFFFF : $c;
        };

        $cBg = $color($arch['bg']);
        $cSurface = $color($arch['surface']);
        $cInk = $color($arch['ink']);
        $cMuted = $color($arch['muted']);
        $cAccent = $color($arch['accent']);
        $cAccent2 = $color($arch['accent2']);
        $cWhite = $color([255, 255, 255]);
        $cLine = $color($tint($arch['muted'], 0.55));
        $cOnAccent = $arch['dark'] ? $color($arch['bg']) : $cWhite;

        imagefill($img, 0, 0, $cBg);

        $rect = static function (float $x, float $y, float $w, float $h, int $col) use ($img, $px): void {
            imagefilledrectangle($img, $px($x), $px($y), $px($x + $w) - 1, $px($y + $h) - 1, $col);
        };
        $rrect = static function (float $x, float $y, float $w, float $h, float $r, int $col) use ($img, $px): void {
            $r = min($r, $w / 2, $h / 2);
            imagefilledrectangle($img, $px($x + $r), $px($y), $px($x + $w - $r) - 1, $px($y + $h) - 1, $col);
            imagefilledrectangle($img, $px($x), $px($y + $r), $px($x + $w) - 1, $px($y + $h - $r) - 1, $col);
            foreach ([[$x + $r, $y + $r], [$x + $w - $r, $y + $r], [$x + $r, $y + $h - $r], [$x + $w - $r, $y + $h - $r]] as [$cx, $cy]) {
                imagefilledellipse($img, $px($cx), $px($cy), max(1, $px($r * 2)), max(1, $px($r * 2)), $col);
            }
        };
        $rule = static function (float $x, float $y, float $w, int $col, float $thickness = 1.0) use ($img, $px): void {
            imagefilledrectangle($img, $px($x), $px($y), $px($x + $w) - 1, $px($y) + max(1, $px($thickness)) - 1, $col);
        };

        $fonts = [
            'sans' => $this->demoFontPath('sans'),
            'sans-bold' => $this->demoFontPath('sans-bold'),
            'serif' => $this->demoFontPath('serif'),
            'serif-bold' => $this->demoFontPath('serif-bold'),
        ];
        $headlineFont = $arch['serif'] ? 'serif-bold' : 'sans-bold';

        $textWidth = static function (string $text, string $font, float $size) use ($fonts, $scale): float {
            $path = $fonts[$font] ?? null;
            if ($path !== null) {
                $box = imagettfbbox(max(1.0, $size * $scale), 0.0, $path, $text);
                if ($box !== false) {
                    return max(0.0, ($box[2] - $box[0]) / $scale);
                }
            }

            return mb_strlen($text) * ($size * 0.55);
        };

        $wrap = static function (string $text, string $font, float $size, float $maxW) use ($textWidth): array {
            $lines = [];
            $current = '';
            foreach (preg_split('/\s+/', trim($text)) ?: [] as $word) {
                if ($word === '') {
                    continue;
                }
                $candidate = $current === '' ? $word : $current.' '.$word;
                if ($current !== '' && $textWidth($candidate, $font, $size) > $maxW) {
                    $lines[] = $current;
                    $current = $word;
                } else {
                    $current = $candidate;
                }
            }
            if ($current !== '') {
                $lines[] = $current;
            }

            return $lines === [] ? [''] : $lines;
        };

        $text = static function (float $x, float $yBaseline, string $str, string $font, float $size, int $col, string $align = 'left') use ($img, $fonts, $px, $textWidth): void {
            $path = $fonts[$font] ?? null;
            $tx = $x;
            if ($align === 'center') {
                $tx = $x - ($textWidth($str, $font, $size) / 2);
            } elseif ($align === 'right') {
                $tx = $x - $textWidth($str, $font, $size);
            }
            if ($path !== null) {
                imagettftext($img, $size, 0.0, $px($tx), $px($yBaseline), $col, $path, $str);
            } else {
                imagestring($img, 5, $px($tx), $px($yBaseline - $size), $str, $col);
            }
        };

        // Draws wrapped copy; returns the y just past the last line.
        $para = static function (float $x, float $y, string $body, string $font, float $size, float $maxW, int $col, float $leading = 1.45) use ($wrap, $text): float {
            $cursor = $y;
            foreach ($wrap($body, $font, $size, $maxW) as $line) {
                $cursor += $size;
                $text($x, $cursor, $line, $font, $size, $col);
                $cursor += $size * ($leading - 1);
            }

            return $cursor + $size * 0.35;
        };

        $paraCenter = static function (float $centerX, float $y, string $body, string $font, float $size, float $maxW, int $col, float $leading = 1.45) use ($wrap, $text): float {
            $cursor = $y;
            foreach ($wrap($body, $font, $size, $maxW) as $line) {
                $cursor += $size;
                $text($centerX, $cursor, $line, $font, $size, $col, 'center');
                $cursor += $size * ($leading - 1);
            }

            return $cursor + $size * 0.35;
        };

        $gradient = static function (float $x, float $y, float $w, float $h, array $top, array $bottom) use ($img, $px, $color): void {
            $steps = max(2, (int) ceil($h / 3));
            for ($i = 0; $i < $steps; $i++) {
                $t = $i / ($steps - 1);
                $rgb = [
                    (int) round($top[0] + (($bottom[0] - $top[0]) * $t)),
                    (int) round($top[1] + (($bottom[1] - $top[1]) * $t)),
                    (int) round($top[2] + (($bottom[2] - $top[2]) * $t)),
                ];
                $yy = $y + (($h / $steps) * $i);
                imagefilledrectangle($img, $px($x), $px($yy), $px($x + $w) - 1, $px($yy + ($h / $steps)) - 1, $color($rgb));
            }
        };

        // Imagery block: gradient sky, sun, layered hills or an arch made
        // of the accent colour, plus jitter so every design differs.
        $visual = static function (float $x, float $y, float $w, float $h, int $variant) use ($img, $px, $gradient, $color, $arch, $shade, $tint, $rand01): void {
            $gradient($x, $y, $w, $h, $tint($arch['accent2'], 0.25), $shade($arch['accent'], 0.08));
            $sunX = $x + ($w * (0.62 + ($rand01() * 0.2)));
            $sunY = $y + ($h * (0.2 + ($rand01() * 0.12)));
            imagefilledellipse($img, $px($sunX), $px($sunY), $px($h * 0.28), $px($h * 0.28), $color($arch['bg']));

            if ($variant % 2 === 0) {
                $archW = min($w * (0.42 + ($rand01() * 0.14)), $h * 0.72);
                $archX = $x + (($w - $archW) / 2);
                $archCol = $color($tint($arch['accent'], 0.35));
                $domeCenterY = $y + ($h * 0.18) + ($archW / 2);
                imagefilledrectangle($img, $px($archX), $px($domeCenterY), $px($archX + $archW) - 1, $px($y + $h) - 1, $archCol);
                imagefilledellipse($img, $px($archX + $archW / 2), $px($domeCenterY), $px($archW), $px($archW), $archCol);
            } else {
                $ridge = static function (float $base, float $amplitude, float $phase, array $rgb) use ($img, $px, $color, $x, $y, $w, $h): void {
                    $points = [$px($x), $px($y + $h)];
                    for ($i = 0; $i <= 6; $i++) {
                        $hx = $x + (($w / 6) * $i);
                        $hy = $y + $h - ($base + (sin(($i * 1.7) + $phase) * $amplitude) + ($i % 2 === 0 ? $amplitude * 0.5 : 0));
                        $points[] = $px($hx);
                        $points[] = $px($hy);
                    }
                    $points[] = $px($x + $w);
                    $points[] = $px($y + $h);
                    imagefilledpolygon($img, $points, $color($rgb));
                };
                $ridge($h * 0.22, $h * 0.06, $rand01() * 3, $shade($arch['accent'], 0.28));
                $ridge($h * 0.08, $h * 0.05, $rand01() * 3, $shade($arch['accent'], 0.48));
            }
        };

        $button = static function (float $x, float $y, string $label, bool $primary) use ($rrect, $text, $textWidth, $cAccent, $cOnAccent, $cInk, $cSurface): float {
            $w = $textWidth($label, 'sans-bold', 15) + 44;
            $h = 38.0;
            if ($primary) {
                $rrect($x, $y, $w, $h, $h / 2, $cAccent);
                $text($x + ($w / 2), $y + 25, $label, 'sans-bold', 15, $cOnAccent, 'center');
            } else {
                $rrect($x, $y, $w, $h, $h / 2, $cSurface);
                $text($x + ($w / 2), $y + 25, $label, 'sans-bold', 15, $cInk, 'center');
            }

            return $w;
        };
        $drawNav = static function (bool $darkNav) use ($rect, $rrect, $text, $textWidth, $rule, $margin, $designW, $cAccent, $cOnAccent, $cInk, $cMuted, $brand, $layout): float {
            $rect($margin, 20, 30, 30, $cAccent);
            $initial = mb_strtoupper(mb_substr($brand, 0, 1));
            $text($margin + 15, 43, $initial, 'sans-bold', 17, $cOnAccent, 'center');
            $text($margin + 42, 44, $brand, 'sans-bold', 19, $darkNav ? $cInk : $cInk);

            $links = $designW >= 700 ? ['Work', 'Studio', 'Journal', 'Contact'] : ['Work', 'Contact'];
            $linkColor = $cMuted;
            $cursor = $margin + 42 + $textWidth($brand, 'sans-bold', 19) + 36;
            foreach ($links as $link) {
                if ($cursor + $textWidth($link, 'sans', 14) > $designW - $margin - 130) {
                    break;
                }
                $text($cursor, 42, $link, 'sans', 14, $linkColor);
                $cursor += $textWidth($link, 'sans', 14) + 26;
            }

            if ($designW >= 700) {
                $label = $layout === 'commerce' ? 'Basket (2)' : 'Start a project';
                $w = $textWidth($label, 'sans-bold', 13) + 32;
                $rrect($designW - $margin - $w, 17, $w, 34, 17, $cAccent);
                $text($designW - $margin - ($w / 2), 40, $label, 'sans-bold', 13, $cOnAccent, 'center');
            }

            $rule($margin, 64, $designW - ($margin * 2), $cInk === $cMuted ? $cInk : $cMuted, 1.0);

            return 64.0;
        };

        $drawStats = static function (float $y) use ($text, $rule, $margin, $contentW, $cMuted, $cAccent, $wide): float {
            $rule($margin, $y, $contentW, $cMuted, 1.0);
            $stats = [['120+', 'Projects shipped'], ['18', 'Design awards'], ['96%', 'Clients who return']];
            $cols = $wide ? 3 : 1;
            $colW = $contentW / $cols;
            $cursor = $y + 22;
            foreach ($stats as $i => [$number, $label]) {
                $rowY = $cols === 1 ? $cursor + ($i * 54) : $cursor;
                $statX = $cols === 1 ? $margin : $margin + ($i * $colW);
                $text($statX, $rowY + 26, $number, 'sans-bold', 26, $cAccent);
                $text($statX, $rowY + 46, $label, 'sans', 13, $cMuted);
            }

            return $y + ($cols === 1 ? 176 : 72);
        };

        $drawCards = static function (float $y, int $setIndex) use ($rrect, $text, $para, $visual, $margin, $contentW, $wide, $designW, $cSurface, $cInk, $cMuted, $cAccent, $cardSets): float {
            $cols = $wide ? 3 : 1;
            $gap = $designW >= 700 ? 24.0 : 0.0;
            $colW = ($contentW - ($gap * ($cols - 1))) / $cols;
            $imgH = $colW * 0.52;
            $set = $cardSets[$setIndex % count($cardSets)];
            $rowH = $imgH + 172;

            foreach ($set as $i => [$title, $copy]) {
                $col = $i % $cols;
                $row = intdiv($i, $cols);
                $cx = $margin + ($col * ($colW + $gap));
                $cy = $y + ($row * ($rowH + 20));
                $rrect($cx, $cy, $colW, $rowH, 12, $cSurface);
                $visual($cx + 10, $cy + 10, $colW - 20, $imgH - 12, $i + $setIndex);
                $textY = $para($cx + 16, $cy + $imgH + 14, $title, 'sans-bold', 16, $colW - 32, $cInk, 1.35);
                $para($cx + 16, $textY + 2, $copy, 'sans', 13, $colW - 32, $cMuted, 1.45);
                $text($cx + 16, $cy + $rowH - 16, 'Read more →', 'sans-bold', 13, $cAccent);
            }

            $rows = (int) ceil(count($set) / $cols);

            return $y + ($rows * ($rowH + 20));
        };

        $drawFooter = static function (float $y) use ($text, $rule, $margin, $designW, $cMuted, $cInk, $brand): void {
            $rule($margin, $y, $designW - ($margin * 2), $cMuted, 1.0);
            $text($margin, $y + 30, '© 2026 '.$brand, 'sans', 12, $cMuted);
            $text($designW - $margin, $y + 30, 'Work · Studio · Contact', 'sans', 12, $cInk, 'right');
        };

        $drawExtraSection = static function (float $y, int $round, float $headingSize) use ($para, $margin, $contentW, $cInk, $drawCards, $arch): float {
            $y = $para($margin, $y, $round % 2 === 0 ? 'More from the studio' : 'Selected notes', $arch['serif'] ? 'serif-bold' : 'sans-bold', $headingSize, $contentW, $cInk, 1.2);

            return $drawCards($y + 8, $round + 1);
        };

        $y = $drawNav($arch['dark']) + 28;

        if ($layout === 'photo-hero') {
            $heroH = $wide ? 330 : 340;
            $visual($margin, $y, $contentW, $heroH, 1);
            $overlayH = $wide ? 205 : 262;
            $overlay = imagecolorallocatealpha($img, 10, 14, 12, 62);
            imagefilledrectangle($img, $px($margin), $px($y + $heroH - $overlayH), $px($margin + $contentW) - 1, $px($y + $heroH) - 1, $overlay === false ? $cInk : $overlay);
            $textY = $para($margin + 28, $y + $heroH - $overlayH + 16, $headline, 'sans-bold', $wide ? 38 : 32, $contentW - 56, $cWhite, 1.25);
            $textY = $para($margin + 28, $textY + 2, $sub, 'sans', 15, min($contentW - 56, 560), $cWhite, 1.4);
            $button($margin + 28, $textY + 6, 'Shop the collection', true);
            $y += $heroH + 34;
        } elseif ($layout === 'swiss') {
            $y = $para($margin, $y + 6, $kicker, 'sans-bold', 13, $contentW, $cAccent, 1.2);
            $y = $para($margin, $y + 10, mb_strtoupper($headline), 'sans-bold', $wide ? 56 : 38, $contentW, $cInk, 1.18);
            $rule($margin, $y + 12, ($wide ? 150 : 100) + ($rand01() * 120), $cAccent, 7);
            $text($margin + $contentW, $y + 36, 'Edition Nº '.str_pad((string) (abs($seedIndex) + 1), 2, '0', STR_PAD_LEFT), 'sans-bold', 13, $cMuted, 'right');
            $y += 44;
            $cols = $wide ? 3 : 1;
            $meta = [['01 — Approach', 'Structure before decoration: a strict grid carries every page.'], ['02 — Type', 'One grotesque family, three sizes, no exceptions.'], ['03 — Colour', 'Black, white, and a single red used sparingly.']];
            $colW = $contentW / $cols;
            $colBottom = $y;
            foreach ($meta as $i => [$label, $body]) {
                $cx = $cols === 1 ? $margin : $margin + ($i * $colW);
                $cy = $cols === 1 ? $y + ($i * 84) : $y;
                $text($cx, $cy + 18, $label, 'sans-bold', 13, $cAccent);
                $colBottom = max($colBottom, $para($cx, $cy + 26, $body, 'sans', 14, $colW - 24, $cInk, 1.45));
            }
            $y = $colBottom + 30;
            foreach ($cardSets[$variant % count($cardSets)] as $i => [$title, $copy]) {
                $text($margin, $y + 30, '0'.($i + 1), 'sans-bold', 30, $cAccent);
                $titleEnd = $para($margin + 90, $y, $title, 'sans-bold', 17, $wide ? $contentW * 0.34 : $contentW - 110, $cInk, 1.35);
                $copyX = $wide ? $margin + ($contentW * 0.46) : $margin + 90;
                $copyY0 = $wide ? $y : $titleEnd + 2;
                $copyEnd = $para($copyX, $copyY0, $copy, 'sans', 13, $wide ? $contentW * 0.5 : $contentW - 110, $cMuted, 1.45);
                $rowBottom = max($titleEnd, $copyEnd);
                $rule($margin, $rowBottom + 10, $contentW, $cLine, 1.0);
                $y = $rowBottom + 26;
            }
            $y += 6;
        } elseif ($layout === 'commerce') {
            $text($designW / 2, $y + 16, mb_strtoupper($kicker), 'sans-bold', 13, $cAccent, 'center');
            $y = $paraCenter($designW / 2, $y + 26, $headline, $headlineFont, $wide ? 42 : 34, $contentW * 0.64, $cInk, 1.22);
            $y = $paraCenter($designW / 2, $y + 4, $sub, 'sans', 16, $contentW * 0.6, $cMuted, 1.5);
            $button($designW / 2 - ($textWidth('Browse the batch', 'sans-bold', 15) + 44) / 2, $y + 10, 'Browse the batch', true);
            $y += 86;

            $products = [['Stoneware dinner set', 'Tableware', '$240'], ['Everyday vase, sand', 'Ceramics', '$68'], ['Linen throw, oat', 'Textiles', '$95'], ['Oak serving board', 'Kitchen', '$74'], ['Glazed tea cups · pair', 'Tableware', '$42'], ['Canvas tote, large', 'Carry', '$58'], ['Beeswax candle set', 'Home', '$28'], ['Woven storage basket', 'Home', '$54']];
            $cols = $wide ? 4 : 2;
            $gap = 20.0;
            $colW = ($contentW - ($gap * ($cols - 1))) / $cols;
            $imgH = $colW * 0.92;
            $rowCount = $wide ? 1 : 2;
            $shown = $cols * $rowCount;
            for ($i = 0; $i < $shown; $i++) {
                [$name, $category, $price] = $products[($i + $variant) % count($products)];
                $cx = $margin + (($i % $cols) * ($colW + $gap));
                $cy = $y + (intdiv($i, $cols) * ($imgH + 118));
                $rrect($cx, $cy, $colW, $imgH + 118, 12, $cSurface);
                $visual($cx + 10, $cy + 10, $colW - 20, $imgH - 16, $i);
                $nameY = $para($cx + 14, $cy + $imgH + 16, $name, 'sans-bold', 13, $colW - 28, $cInk, 1.3);
                $text($cx + 14, $nameY + 14, $category, 'sans', 12, $cMuted);
                $text($cx + 14, $cy + $imgH + 96, $price, 'sans-bold', 15, $cAccent);
                $pillW = $textWidth('Add', 'sans-bold', 12) + 26;
                $rrect($cx + $colW - $pillW - 12, $cy + $imgH + 76, $pillW, 28, 14, $cAccent);
                $text($cx + $colW - ($pillW / 2) - 12, $cy + $imgH + 96, 'Add', 'sans-bold', 12, $cOnAccent, 'center');
            }
            $y += ($rowCount * ($imgH + 118)) + 8;
            $rect($margin, $y, $contentW, 54, $cAccent);
            $text($designW / 2, $y + 34, 'Free shipping over $150 — handmade in small batches', 'sans-bold', 15, $cOnAccent, 'center');
            $y += 54;
        } elseif ($layout === 'dark-bento') {
            $y = $para($margin, $y + 4, '● '.$kicker, 'sans-bold', 13, $contentW, $cAccent, 1.2);
            $y = $para($margin, $y + 12, $headline, 'sans-bold', $wide ? 44 : 36, $wide ? $contentW * 0.85 : $contentW, $cInk, 1.22);
            $y = $para($margin, $y + 2, $sub, 'sans', 16, $wide ? $contentW * 0.58 : $contentW, $cMuted, 1.5);
            $bx = $button($margin, $y + 10, 'Start free', true);
            $button($margin + $bx + 14, $y + 10, 'Watch the tour', false);
            $y += 76;

            $tileGap = 20.0;
            $bigW = $wide ? $contentW * 0.52 : $contentW;
            $bigH = 200.0;
            $rrect($margin, $y, $bigW, $bigH, 14, $cSurface);
            $text($margin + 22, $y + 40, 'Weekly active teams', 'sans', 13, $cMuted);
            $text($margin + 22, $y + 82, '48,210', 'sans-bold', 36, $cInk);
            $barBase = $y + $bigH - 28;
            for ($i = 0; $i < 9; $i++) {
                $barH = 26 + ($rand01() * 52);
                $barX = $margin + 22 + ($i * (($bigW - 44) / 9));
                $barW = ($bigW - 44) / 11;
                $rect($barX, $barBase - $barH, $barW, $barH, $i % 3 === 0 ? $cAccent2 : $cAccent);
            }

            $sideX = $margin + $bigW + $tileGap;
            $sideW = $contentW - $bigW - $tileGap;
            $tiles = [['38ms', 'median query latency', $cAccent], ['99.98%', 'uptime, trailing 90 days', $cAccent2], ['4.1×', 'faster than the old stack', $cAccent]];
            $tileH = ($bigH - ($tileGap * 2)) / 3;
            foreach ($tiles as $i => [$number, $label, $numColor]) {
                $ty = $y + ($i * ($tileH + $tileGap));
                $tw = $wide ? $sideW : $contentW;
                $tx = $wide ? $sideX : $margin;
                $tt = $wide ? $ty : $y + $bigH + $tileGap + ($i * ($tileH + $tileGap));
                $rrect($tx, $tt, $tw, $tileH, 14, $cSurface);
                $text($tx + 20, $tt + 32, $number, 'sans-bold', 24, $numColor);
                $text($tx + 20, $tt + 52, $label, 'sans', 12, $cMuted);
            }
            $y += $bigH + ($wide ? 0 : ($tileGap + (3 * ($tileH + $tileGap)))) + 30;
        } else {
            // Split heroes: editorial (visual) and saas (dashboard mock).
            $split = $wide;
            $textW = $split ? $contentW * 0.52 : $contentW;
            $heroY = $y;
            $heroY = $para($margin, $heroY + 4, mb_strtoupper($kicker), 'sans-bold', 13, $textW, $cAccent, 1.2);
            $heroY = $para($margin, $heroY + 12, $headline, $headlineFont, $wide ? 46 : 36, $textW, $cInk, 1.25);
            $heroY = $para($margin, $heroY + 2, $sub, 'sans', 16, $textW - 8, $cMuted, 1.5);
            $buttonY = $heroY + 8;
            $bx = $button($margin, $buttonY, $layout === 'saas' ? 'Start free trial' : 'Read the latest issue', true);
            $heroY = $buttonY + 38;
            if ($wide || $layout === 'saas') {
                $secondLabel = $layout === 'saas' ? 'Book a demo' : 'Browse the archive';
                $secondW = $textWidth($secondLabel, 'sans-bold', 15) + 44;
                $secondX = $margin + $bx + 14;
                $secondY = $buttonY;
                if ($secondX + $secondW > $margin + $textW) {
                    $secondX = $margin;
                    $secondY = $buttonY + 50;
                }
                $button($secondX, $secondY, $secondLabel, false);
                $heroY = $secondY + 38;
            }
            $heroY += 28;
            if ($layout === 'saas') {
                foreach (['No credit card required', 'Set up in minutes'] as $tick) {
                    $text($margin, $heroY + 16, '✓ '.$tick, 'sans', 13, $cMuted);
                    $heroY += 24;
                }
            }

            $visualX = $split ? $margin + $textW + 36 : $margin;
            $visualW = $split ? $contentW - $textW - 36 : $contentW;
            $visualY = $split ? $y + 6 : $heroY + 14;
            $visualH = $split ? 320 : 230;

            if ($layout === 'saas') {
                $rect($visualX + 10, $visualY + 12, $visualW, $visualH, $cLine);
                $rrect($visualX, $visualY, $visualW, $visualH, 14, $cSurface);
                $rect($visualX, $visualY, $visualW, 34, $color($tint($arch['bg'], 0.4)));
                foreach ([$arch['accent'], $arch['accent2'], $arch['muted']] as $i => $dotRgb) {
                    imagefilledellipse($img, $px($visualX + 20 + ($i * 18)), $px($visualY + 17), $px(10), $px(10), $color($dotRgb));
                }
                $text($visualX + 70, $visualY + 22, 'Revenue — last 12 weeks', 'sans-bold', 12, $cInk);
                $sidebarW = max(92.0, $visualW * 0.3);
                $rect($visualX, $visualY + 34, $sidebarW, $visualH - 34, $color($tint($arch['bg'], 0.3)));
                foreach (['Overview', 'Reports', 'Clients', 'Settings'] as $i => $item) {
                    $text($visualX + 12, $visualY + 66 + ($i * 30), $item, $i === 0 ? 'sans-bold' : 'sans', 11, $i === 0 ? $cAccent : $cMuted);
                }
                $chartBase = $visualY + $visualH - 26;
                $chartX = $visualX + $sidebarW + 18;
                $chartW = $visualW - $sidebarW - 36;
                for ($i = 0; $i < 8; $i++) {
                    $barH = 40 + ($rand01() * 110);
                    $barX = $chartX + ($i * ($chartW / 8));
                    $rect($barX, $chartBase - $barH, $chartW / 14, $barH, $i % 3 === 0 ? $cAccent2 : $cAccent);
                }
                $text($chartX, $visualY + 70, '$128.4k', 'sans-bold', 22, $cInk);
                $text($chartX, $visualY + 92, $visualW >= 400 ? 'vs $104.2k previous period' : 'vs prior period', 'sans', 12, $cMuted);
            } else {
                $visual($visualX, $visualY, $visualW, $visualH, $variant);
                $text($visualX, $visualY + $visualH + 24, 'Photograph: the studio archive, spring light.', 'serif', 12, $cMuted);
                $visualY += $visualH + 34;
            }

            if ($layout === 'saas' && ! $split) {
                $y = $visualY + $visualH + 24;
            } elseif ($split) {
                $y = max($heroY, $visualY) + 30;
            } else {
                // Editorial stacked: $visualY already advanced past the caption.
                $y = $visualY + 6;
            }
        }

        if ($layout === 'editorial' || $layout === 'saas' || $layout === 'photo-hero') {
            $y = $drawStats($y + 6);
            $y = $drawCards($y + 18, $variant);
        }

        $round = 0;
        while ($y + 430 < $designH - 90 && $round < 4) {
            $y = $drawExtraSection($y + 24, $round, $arch['serif'] ? 28 : 26);
            $round++;
        }

        if ($designH >= 800) {
            // Tall captures (full page / mobile): fill remaining space
            // with compact text bands, then pin the footer to the foot
            // of the page — but only when the content actually fits
            // above it, never drawn over live content.
            $footerY = $designH - 64;
            while ($y + 160 < $footerY - 10 && $round < 6) {
                $y = $para($margin, $y + 24, $round % 2 === 0 ? 'Notes from the studio' : 'From the archive', $arch['serif'] ? 'serif-bold' : 'sans-bold', 26, $contentW, $cInk, 1.2);
                $y = $para($margin, $y + 4, $sub.' We publish new work here every month, and the archive stays open to everyone.', 'sans', 15, $contentW * 0.72, $cMuted, 1.5);
                $round++;
            }
            if ($y + 70 < $footerY) {
                $drawFooter($footerY);
            } elseif ($y + 48 < $designH) {
                $drawFooter($y + 6);
            }
        } elseif ($y + 56 <= $designH) {
            $drawFooter($y + 8);
        }

        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }
}
