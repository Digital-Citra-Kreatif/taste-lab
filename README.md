# Taste Lab

Internal web design taste learning and synthesis application built on Laravel 13 and `sunrice/admin`. See [SPEC.md](SPEC.md) for the full product and architecture specification.

## Requirements

- PHP 8.4+ (`pdo_sqlite`, `gd` or `imagick`, `fileinfo`, `mbstring`, `xml`, `curl`, `zip`, `bcmath`)
- Composer 2.8+
- Node.js 22+ and npm

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite

# Install sunrice/admin, run migrations, sync permissions and seed roles (admin, designer, viewer)
php artisan sunrice:install --roles --no-user

# Build Taste Lab's admin Inertia/React bundle and publish panel + plugin assets
npm install
npm run build
php artisan sunrice:assets

# Create your first super-admin user
php artisan sunrice:make-admin
```

Start the local server and queue worker:

```bash
php artisan serve
php artisan queue:work
```

Open `/admin` (root `/` redirects to `/admin`).

## Sibling Packages

`composer.json` configures Composer path repositories for the two companion packages being built in parallel:

- `/home/henry/Desktop/projects/preference-engine`
- `/home/henry/Desktop/projects/laravel-decisions`

Neither package has a `composer.json` yet, so they are **not** in `require` yet. Once `preference-engine` and `laravel-decisions` have their `composer.json` files, require them with Composer (and switch the repository `url`s to relative `../preference-engine` and `../laravel-decisions` or VCS/Packagist URLs when moving out of local development).

## Roles & Permissions

Taste Lab uses `sunrice/admin`'s `spatie/laravel-permission` integration (`TasteLab\Admin\Permissions` and `TasteLab\Admin\TastePlugin`). Running `php artisan sunrice:roles` (or `sunrice:install --roles`) creates:

- **`admin`**: Full access to Taste Lab (projects, library management, taxonomy, AI usage/call log, Taste Lab settings) and panel administration (excluding `sunrice.ai.run-commands` and `sunrice.ai.error-log`, which stay with `super-admin`).
- **`designer`**: Create/manage projects, run/reset evaluations and swipe sessions, run Create, and view the design library and coverage dashboard read-only.
- **`viewer`**: Read projects, taste profiles, and generated directions/sheets.

## Environment Keys

Defaults live in `config/taste.php`, `config/database.php`, `config/filesystems.php`, and `.env.example`:

| Key | Default | Purpose |
|---|---|---|
| `DB_CONNECTION` | `sqlite` | Default database driver (`sqlite` uses WAL mode, `IMMEDIATE` transactions, 5000 ms busy timeout) |
| `QUEUE_CONNECTION` | `database` | Queue driver for curation, AI and Create jobs |
| `TASTE_STORAGE_DISK` | `taste` | Filesystem disk for captures and generated assets |
| `TASTE_DISK_DRIVER` | `local` | `local` (`storage/app/taste`) or `s3` (uses `TASTE_S3_*` or `AWS_*`) |
| `OPENROUTER_API_KEY` | — | OpenRouter API key (tiers, Decisions API, embeddings) |
| `OPENROUTER_API_URL` | `https://openrouter.ai/api/v1` | OpenRouter base URL |
| `META_API_KEY` | — | Meta API key (`cheap` tier primary: `muse-ember-1.1`) |
| `META_API_URL` | `https://api.meta.ai/v1` | Meta API base URL |
| `FIRECRAWL_API_KEY` | — | Firecrawl v2 API key (gallery/search discovery & page captures) |
| `FIRECRAWL_API_URL` | `https://api.firecrawl.dev/v2` | Firecrawl v2 base URL |
| `TASTE_TIER_*_PROVIDER` / `TASTE_TIER_*_MODEL` | See `config/taste.php` | Override `CHEAP`, `PROFILE`, `CREATE`, `IMAGE` primary models |
| `TASTE_DECISIONS_MODEL` | `typesafe/jev-1.14` | Primary Decisions API model |
| `TASTE_DECISIONS_TIMEOUT_SECONDS` | `20` | Decisions API request timeout (seconds) |
| `TASTE_EMBEDDINGS_PROVIDER` / `TASTE_EMBEDDINGS_MODEL` | `openrouter` / `google/gemini-embedding-2` | Embedding model for design vectors |
| `TASTE_AI_TIMEOUT_SECONDS` | `60` | Default AI request timeout (seconds) |
| `TASTE_AI_STORE_PROMPTS` | `false` | Store prompt bodies in `taste_ai_calls` for debugging |
| `TASTE_AI_PROMPT_RETENTION_DAYS` | `14` | Days before stored prompt bodies are pruned |
| `TASTE_BUDGET_CURATION_MONTHLY_USD` | `50` | Monthly curation spend cap (USD) |
| `TASTE_BUDGET_PROJECT_CREATE_USD` | `10` | Per-project Create spend cap (USD) |
| `TASTE_BUDGET_GLOBAL_DAILY_USD` | `20` | Global daily AI spend cap (USD) |
| `TASTE_EVAL_*` | See `config/taste.php` | Prior/inherit variance, round/cold-start sizes, policy weights, convergence thresholds |
| `TASTE_QUALITY_*` / `TASTE_DEDUPE_MAX_COSINE` | `0.85` / `0.30` / `0.60` / `0.97` | Quality gate and dedupe thresholds |
| `TASTE_SWIPE_HIDE_SOURCE` | `true` | Hide source names/URLs while swiping |
| `TASTE_CREATE_*` / `TASTE_CLONE_*` | See `config/taste.php` | Reference cap, direction count, clone check thresholds |

## Commands

```bash
# Quality checks
composer test        # Clear config cache and run Pest test suite
composer lint        # Check code formatting with Laravel Pint
composer lint:fix    # Auto-fix formatting with Laravel Pint
composer analyse     # Run Larastan static analysis (level 8)

# Frontend bundle
npm run typecheck    # TypeScript check
npm run build        # Typecheck + Vite build into resources/dist
npm run dev          # Watch mode for Taste Lab admin React pages
php artisan sunrice:assets  # Publish panel + Taste Lab assets to public/vendor/

# Permissions & users
php artisan sunrice:sync-permissions
php artisan sunrice:roles
php artisan sunrice:make-admin

# Prune stored AI prompt/response bodies older than retention days (also scheduled daily)
php artisan taste:ai:prune-prompts

# Seed taxonomy v1 and curated design sources
php artisan db:seed --class=TaxonomyV1Seeder
php artisan db:seed --class=SourcesSeeder

# Curation pipeline commands
php artisan taste:curate                 # Discover & queue all active sources
php artisan taste:capture https://...    # Capture one or more URLs directly
php artisan taste:pipeline:rerun ai --status=processing  # Finish describe -> tag -> embed -> quality gate on captured sites
php artisan taste:retag                  # Re-tag affected attributes after taxonomy version bump
php artisan taste:reembed                # Re-embed library with progress bar
```

## Curator Pipeline & Taxonomy Disambiguation

- **Entry point (`TasteLab\Curation\Services\CurationPipeline`)**: Orchestrates `discover` (`gallery`, `own`, `manual`, `search`) → `capture` (Firecrawl v2 `scrapeForCapture` storing `fold.webp`, `fold.png` for vision/Decisions models, `full.webp` capped at 12,000 px, `mobile.webp` capped at 8,000 px, 480w `thumb.webp`, BlurHash, gzipped `rawHtml`, and `branding` JSON, with 12-month re-capture policy) → `measure` (deterministic k-means palette, WCAG contrast, ~2,143-family bundled font lookup with Decisions fallback for unknown families, type ratio, page height, section count, image share, and motion library bitmask) → `describe` (`cheap` tier JSON) → `tag` (`DecisionsRunner`) → `embed` (image + text float32 BLOBs) → `qualityGateAndDedupe` (`published` / `review` / `rejected` / `duplicate`).
- **Bake-off `minimal` mitigation (`database/seeders/taxonomy_v1.php` & `TaggingService`)**: Following the W3 bake-off finding (`docs/bakeoff.md`), `visual_style` criteria for `minimal` were tightened so `minimal` applies only when no more specific style (`swiss_grid`, `brutalist`, `editorial`, `luxury`, `corporate_clean`, etc.) fits. Additionally, when `config('taste.curation.per_style_noul', true)` is enabled, `TaggingService` bundles 12 per-style Noul questions (`visual_style_is_<option>`) into the same Decisions request alongside `visual_style` Choice (marginal zero extra image-token cost), stores the per-style Noul probabilities in `capture.measured['visual_style_noul']`, and disambiguates low-confidence `minimal` selections when a specific style exceeds `per_style_noul_override_threshold`.
- **Finishing AI stages after capture-only runs**: If OpenRouter credits were unavailable during initial capture/measurement (`--capture-only`), run this single command once OpenRouter credits are topped up (with `php artisan queue:work` running, or add `--sync`):

```bash
php artisan taste:pipeline:rerun ai --status=processing
```

## AI Tiers, Decisions, Embeddings & Budgets

- **Tier service (`TasteLab\Ai\Tiers\TierClient`)**: Runs `cheap`, `profile`, `create`, and `image` tasks across `config('taste.tiers')` (`openrouter` and `meta` OpenAI-compatible providers) with failover on connection/timeout, 402, 408, 429, and 5xx errors (never 400/422), one repair retry for structured JSON schema outputs, and automatic WebP → PNG conversion for vision inputs (`TasteLab\Ai\Support\ImageFormatConverter`).
- **Decisions (`TasteLab\Ai\Decisions\DecisionsRunner`)**: Configures `taste-lab/laravel-decisions` from `config('taste.decisions')` (with forever response caching per SPEC §11.5), converts WebP inputs to PNG/JPEG before sending, logs every attempt via `DecisionAttempted`, and falls back to the `cheap` tier with structured JSON mapped into package answer types (flagged `uncalibrated`) when all Decisions models fail.
- **Embeddings (`TasteLab\Ai\Embeddings\EmbeddingsClient`)**: Calls OpenRouter's `/embeddings` endpoint for text and image inputs (`config('taste.embeddings')`), returning `EmbeddingResult` (`vector`, `model`, `dims`, float32 packing helpers) with no request-time fallback.
- **Call log, budgets & admin UI**: Every attempt across all three paths writes to `taste_ai_calls` (`TasteLab\Ai\Models\AiCall`) with `cost_usd` from `usage.cost`. `TasteLab\Ai\Budgets\BudgetGuard` and `TasteLab\Ai\Jobs\Middleware\EnforceAiBudget` enforce `global_daily_usd`, `curation_monthly_usd`, and `project_create_usd` caps, releasing queued jobs with a delay and notifying admins via database notifications. Admin screens at `/admin/taste/ai/usage`, `/admin/taste/ai/calls`, and `/admin/settings/taste` provide usage breakdowns, filterable call logs, and DB-backed overrides (`TasteLab\Settings\TasteSettings`).
