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

The two companion packages are installed from their **private GitHub repositories** via Composer VCS repositories (see `composer.json`):

- `taste-lab/preference-engine` — https://github.com/Digital-Citra-Kreatif/preference-engine
- `taste-lab/laravel-decisions` — https://github.com/Digital-Citra-Kreatif/laravel-decisions

Both are required at **`^0.1`**, i.e. the `v0.1.0` tags cut on each repo's `main` (2026-12-12). Tags (rather than `dev-main`) keep installs reproducible: `composer.lock` pins the exact tag commits, and a fresh clone installs with a plain `composer install`. To move to a newer release, tag it in the package repo (e.g. `v0.2.0`), bump the constraint here if needed, then run `composer update taste-lab/preference-engine taste-lab/laravel-decisions` and commit the updated lock.

Because both repos are private, Composer needs GitHub credentials on the machine. Either sign in with SSH keys / `gh`, or store a token in your **global** Composer config (never in this repo):

```bash
composer config --global github-oauth.github.com "$(gh auth token)"
```

### Developing a package locally

The committed default is always GitHub. To work against a local checkout instead, temporarily swap the VCS repository for a path repository (and requirements back to `@dev`), update just the two packages, and **revert `composer.json`/`composer.lock` before committing**:

```jsonc
// composer.json (temporary, local only — do not commit)
"repositories": [
    { "type": "path", "url": "/path/to/preference-engine", "options": { "symlink": true } },
    { "type": "path", "url": "/path/to/laravel-decisions", "options": { "symlink": true } }
],
// "require": { "taste-lab/preference-engine": "@dev", "taste-lab/laravel-decisions": "@dev" }
```

```bash
composer update taste-lab/preference-engine taste-lab/laravel-decisions
# ...work on the package...
git restore composer.json composer.lock   # back to the GitHub defaults
composer install                          # reinstall the tagged releases
```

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
| `TASTE_FAKE_AI` | `false` | Offline demo mode: bind deterministic fake Tier/Decisions/Embeddings clients (no paid calls). Local/demo only — the app refuses to boot with it in production |
| `TASTE_AI_PROFILE` | `multi` | `ember` pins every AI stage to Meta `muse-ember-1.1` with **no OpenRouter calls** (cheap/profile/create tiers, Decisions routed straight to the Ember structured fallback flagged `uncalibrated`, embeddings deferred, image tier off). See "Ember-only mode" below |
| `TASTE_STORAGE_DISK` | `taste` | Filesystem disk for captures and generated assets |
| `TASTE_DISK_DRIVER` | `local` | `local` (`storage/app/taste`) or `s3` (uses `TASTE_S3_*` or `AWS_*`). **Create is local-only in v1**: it renders/packages through local filesystem paths, so Create fails fast with a clear error when the taste disk driver is not `local` — set `TASTE_DISK_DRIVER=local` to run Create |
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

# Rebuild an evaluation session posterior and convergence report from its recorded swipes
php artisan taste:session:replay <session_id>

# Fail Create runs left pending/processing by a dead worker as `failed: interrupted`
php artisan taste:create:sweep-interrupted

# Seed taxonomy v1 and curated design sources
php artisan db:seed --class=TaxonomyV1Seeder
php artisan db:seed --class=SourcesSeeder

# Offline pilot rehearsal: taxonomy, local admin (credentials printed), ~120
# swipeable demo designs with fake-AI tags/embeddings, one demo project.
# Requires TASTE_FAKE_AI=true in .env (see "Offline demo mode" below).
php artisan taste:demo:seed

# Full-flow browser test at 1440px + 390px (Playwright; needs the demo seed above)
npm run test:e2e

# Curation pipeline commands
php artisan taste:curate                 # Discover & queue all active sources
php artisan taste:capture https://...    # Capture one or more URLs directly
php artisan taste:pipeline:rerun ai --status=processing  # Finish describe -> tag -> embed -> quality gate on captured sites
php artisan taste:retag                  # Re-tag affected attributes after taxonomy version bump
php artisan taste:reembed                # Re-embed library with progress bar
```

## Ember-only mode (`TASTE_AI_PROFILE=ember`)

Set `TASTE_AI_PROFILE=ember` in `.env` to run **every AI stage on Meta `muse-ember-1.1` directly** (`meta` provider, `https://api.meta.ai/v1`) with **no OpenRouter calls at all** — useful while OpenRouter is unfunded (any OpenRouter call would return HTTP 402). Unset it (or set `multi`) to restore the configured multi-provider chains.

While on:

- **Tiers**: `cheap`, `profile` and `create` are a single `meta` / `muse-ember-1.1` step with no fallbacks (`ModelChain` enforces this at runtime, so DB settings and config overrides cannot reintroduce OpenRouter). Structured JSON output and vision images go through the same `TierClient` paths as the cheap tier normally does on Meta.
- **Decisions** (tagging, quality gate, font classification, swipe-comment parsing, generation tagging, clone-check judgments): `DecisionsRunner` skips the OpenRouter Decisions API (Jev) entirely and answers via the cheap-tier Ember structured fallback, honestly flagged `uncalibrated` exactly like a Decisions failure fallback.
- **Embeddings**: Meta offers no embedding model, so the embed stage is **deferred (skipped, not failed)** — designs still publish and enter evaluations. Similarity falls back to tag/measurement agreement, dedupe falls back to perceptual-hash matching on fold screenshots, the evaluation loader already handles missing embeddings (feature-vector clustering), and the clone check reports `skipped: no embeddings` instead of an error. `php artisan taste:reembed` refuses with a deferred message while the flag is on; unset it (OpenRouter funded) and re-run to backfill vectors for the whole library.
- **Image tier**: stays off (Meta has no image model; `TASTE_CREATE_IMAGES_ENABLED=false`).
- **Settings page**: shows an "Ember-only mode is in effect" banner; DB tier/Decisions/embeddings values are saved but ignored (budgets/timeouts still sync) until the env flag is unset.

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

## Evaluate Service (SPEC §8)

- **Adapters & caching (`App\Services\Taste\Evaluation\*`)**: `FeatureSpaceBuilder` builds `TasteLab\PreferenceEngine\Feature\FeatureSpace` per `taxonomy_version`; `LibraryStatsRepository` caches measured attribute means/stds and explore k-means cluster assignments (automatically invalidated on `Design`, `DesignCapture`, `DesignAttribute`, and `TaxonomyAttribute` changes); `DesignItem` adapts each design's current capture, taxonomy version, manual overrides (winning over AI/measured), and image embedding; `EngineSettingsFactory` maps all `config('taste.evaluation')` and session-snapshotted settings into `TasteLab\PreferenceEngine\Config\Settings`.
- **Session initialization (`App\Services\Taste\EvaluationSessionInitializer`)**: Bound to `SessionInitializer`; supports `blank` (cold-start stratified round), `from_project` (inherited weights with inflated variance and targeted round, falling back to blank if `effective_weights` is empty), and `continue` (previous posterior aligned to current `FeatureSpace`).
- **Session orchestration (`App\Services\Taste\EvaluateService`)**: Exposes `next()`, `recordSwipe()` (idempotent on active `(session_id, design_id)`, stores `predicted_p` and compressed `posterior_before`, applies verdict weights and `config('taste.evaluation.chips')` focused updates), `undoLast()`, `finish()`, `keepGoing()`, `buildNextRound()`, `summary()`, and `replay()`. Auto-concludes via `EvaluationSessionService::conclude()` (firing `SessionConcluded`) on convergence or `max_swipes` cap.
- **Comment parsing (`App\Jobs\Taste\ParseSwipeCommentJob`)**: Queued with `EnforceAiBudget`; sends per-group `Choice` (`praises` / `criticizes` / `not_mentioned`) + `is_actionable_feedback` `Noul` via `DecisionsRunner`, stores `parsed_signals`, and applies focused updates onto the current posterior.

## Taste Profile & Review Board (SPEC §9)

- **Profile generation (`App\Listeners\Taste\QueueProfileGeneration`, `App\Jobs\Taste\GenerateProfileJob`, `App\Services\Taste\Profile\*`)**: Listens to `SessionConcluded`, assembles `ProfileExporter` output, up to 8 liked (super likes first) and 5 disliked designs with PNG/JPEG fold thumbnails (never WebP), chip counts, comments, `mixed_taste` 2-cluster summaries, and the project brief, then runs `TierClient::runStructured()` on the `profile` tier with JSON-schema repair retry + failover. `ProfileGroundingChecker` enforces attribute/direction matching, copies exporter confidence, validates matching-verdict evidence IDs, logs/drops invalid items, and retries once then fails over if > 20% are dropped.
- **Effective profile (`App\Services\Taste\EffectiveProfileService`)**: Pure `posterior ⊕ overrides` computation (`like`/`dislike` → `±strength` with variance `0.05`, `neutral` → `0`, strength slider, moodboard pin/exclude filtering) storing `effective_weights` for session inheritance (`from_project`) and Create.
- **Review board (`/admin/taste/projects/{project}/profile`, `ProjectProfilesController`, `Taste/Projects/Profile`)**: Like · Neutral · Dislike columns with drag-and-drop overrides, strength slider and evidence modal, moodboard masonry with pin ("This is exactly it") and exclude, editable Markdown narrative (with confirmation before replacing edited text), designer notes, unclear list with *Refine these* (`EvaluateService::keepGoing()`), profile confirmation (locks version, sets `confirmed_profile_id`, project → `profiled`), and copy-on-write versioning with a diff view against the confirmed baseline.

## Create Engine (SPEC §10)

- **Run orchestration (`App\Services\Taste\Create\CreateRunService`, `App\Jobs\Taste\RunCreateJob`)**: From the confirmed effective profile and the liked/pinned reference pool it builds the reference set, trait map, brief+tokens, page directions (rendered to screenshots), optional generated images, and clone checks — writing progress onto the brief generation row for the review sheet to poll. Runs are capped by `taste.budgets.project_create_usd`. The pending brief row is persisted with an idempotency key (per user+project+confirmed profile) **before** dispatch, so duplicate submits return the same run instead of funding a second paid run; the review sheet polls that run by id with the button disabled while pending, execution is locked per run, and the job runs on the dedicated `create` queue connection whose `retry_after` (2100s) exceeds the 1800s job timeout. `php artisan taste:create:sweep-interrupted` marks stale pending/processing runs from dead workers terminal as `failed: interrupted` and frees their idempotency keys. Create storage is local-only for v1 (see `TASTE_DISK_DRIVER` above).
- **Reference set (`ReferenceSetSelector`)**: Greedy set cover over liked traits (pinned forced in, excluded removed), padded to the target count with the highest-scoring remaining references when coverage saturates early — a handful of strong references covering every trait must not fail the minimum-count rule.
- **Trait map (`TraitMapBuilder`)**: Each liked trait cites the reference exhibiting it best, subject to the cap that no reference supplies more than `taste.create.reference_max_trait_share` (25%) of traits. Scarce traits (few strong exhibitors) are assigned first so generalists cannot fill their only reference's cap; trait lists that are infeasible under the cap for the selected reference count are trimmed weakest-first via `fitWithinCapacity()` and surface as uncovered traits. The stored/UI map is labelled `intended_influence`: it is the planned inspiration handed to the generator, not verified attribution of what the output actually used.
- **Brief + tokens (`CreateBriefService`)**: `create` tier structured JSON (concept, sections, typography, palette with hex roles, spacing, radius, imagery, motion, explicit bans from disliked traits, mirrored W3C-style tokens), schema-validated with a domain validator (non-empty bans when dislikes exist, 6-digit hex palette).
- **Directions (`DirectionGenerationService`, `HtmlDirectionValidator`)**: One self-contained static HTML file per direction (inline CSS, real brief copy), validated in code with one repair retry against a parsed static allowlist: no scripts, event attributes, iframes/objects/embeds/forms, or remote resource loads of any kind (no web fonts or remote images/CSS) — only local relative assets and inline raster data URIs. `BrowsershotDirectionRenderer` re-validates before rendering, then renders at capture viewports with JavaScript disabled, request interception aborting every non-local/non-data request, and per-render timeout plus HTML/screenshot size limits (3 PNG screenshots per direction). The review sheet previews directions in a sandboxed iframe (no `allow-scripts`/`allow-same-origin`) and the preview route serves only sanitized markup with strict CSP/`nosniff` headers; ZIP exports contain only that sanitized markup.
- **Clone check (`CloneCheckService`)**: Image-embedding cosine of each direction fold against every reference and the library's nearest designs (configurable threshold, default 0.92), plus a Decisions near-copy/layout-similarity check against the nearest references. The Decisions score position (zero-based in laravel-decisions) is converted back to the 1–5 scale before thresholding. Each check records expected vs completed comparisons and a status — `passed` / `flagged` / `incomplete` / `failed`: missing embeddings/images, an empty library index, or fallback/synthetic Decisions answers are `incomplete`, never passed. Only a calibrated breach is `flagged` and regenerates once naming the failing reference. A flagged, incomplete, or failed direction cannot export its ZIP until a reviewer records a decision (who, when, note) on the review sheet.
- **Review sheet & exports (`/admin/taste/projects/{project}/create`, `ProjectCreateController`, `Taste/Projects/CreateRuns`)**: Per-direction sandboxed preview and screenshot beside its intended-influence trait map, clone-check status with expected/completed comparisons, tokens as JSON/CSS, brief as Markdown, direction ZIP export (sanitized HTML + screenshots + only images actually referenced by the markup), and like/dislike voting on directions that feeds back into the profile as generation swipes. The optional generated-image checkbox is hidden (and the run option ignored server-side) until `TASTE_CREATE_IMAGES_ENABLED=true` wires generated assets into the HTML.

## Offline Demo Mode & Pilot Rehearsal (W13)

- **Fake AI (`TASTE_FAKE_AI=true`)**: `TasteLab\Ai\TasteAiServiceProvider` binds `FakeTierClient`, `FakeDecisionsRunner`, and `FakeEmbeddingsClient` (`src/Ai/Fake/`) instead of the real paid clients. Outputs are deterministic (same input → same answer) and plausible: grounded demo profiles built from the exporter payload, briefs/directions synthesized from the prompt payload, coherent Decisions answers (visual-style choice agrees with its per-style Nouls, comment keywords drive group choices, quality-gate/clone-check values pass), hash-based normalized embeddings, and PNG generated images. A "Demo mode — fake AI" badge is shared to every admin page via the panel (`tasteFakeAi` Inertia prop). The provider refuses to boot in production with the flag on, and `phpunit.xml` forces it off for tests. Note: `php artisan serve` does not inherit shell-exported variables — put `TASTE_FAKE_AI=true` (and `QUEUE_CONNECTION=sync` for inline jobs) in `.env` for rehearsals.
- **Demo seed (`php artisan taste:demo:seed`)**: Seeds taxonomy v1, sources and roles, a local admin (credentials printed, e.g. `admin@taste-lab.local` / `Demo-admin-123!`), ~120 published designs (real captures from `bakeoff/captures/` or the taste disk when present, topped up with generated compositions) run through describe/tag/embed/quality-gate using the fake clients so they are fully swipeable, and one demo project. Refuses to run in production without `--force`. Demo embeddings are stored under the configured embedding model name; after topping up real credits, overwrite them with `php artisan taste:pipeline:rerun ai --status=processing --force` plus `php artisan taste:reembed`.
- **End-to-end browser test (`npm run test:e2e`)**: Playwright (Chromium) drives the full pilot flow at 1440px and 390px — login, create project, start evaluation, cold-start and round swipes (like, dislike, super like, why chip, comment, undo, expand, round break), finish, profile generation, board override, moodboard pin, confirm, create run, review sheet, ZIP export — saving screenshots to `docs/screenshots/e2e/`. Prerequisites: migrated DB, `taste:demo:seed`, and the `.env` demo flags above.
- **Pilot runbook**: See [docs/pilot.md](docs/pilot.md) for clean-checkout setup, finishing the paid curator stages after a credit top-up, resuming the model bake-off (`docs/bakeoff.md`), inviting pilot users with the right roles, questions to ask them, telemetry to read afterwards (swipe counts, convergence, dwell time, profile edits), and rerunning the preference-engine simulation with tuned defaults.
