# Taste Lab Pilot Runbook (W13)

Owner runbook for the internal pilot: 3 internal people run real evaluations on the seeded library, then review profiles and create runs. The whole flow was rehearsed end to end offline (fake AI, no paid calls) in W13a — see `docs/screenshots/e2e/` and `npm run test:e2e`. This document is the bridge from that rehearsal to the real pilot once OpenRouter credits are topped up.

---

## 1. Prerequisites

- PHP 8.4+ (`pdo_sqlite`, `gd` or `imagick`, `fileinfo`, `mbstring`, `xml`, `curl`, `zip`, `bcmath`), Composer 2.8+, Node.js 22+.
- GitHub access to the two private sibling package repos (`Digital-Citra-Kreatif/preference-engine`, `Digital-Citra-Kreatif/laravel-decisions`) — `composer.json` installs them as VCS repositories at `^0.1` (the `v0.1.0` tags), so `composer install` works from a clean clone with no local checkouts. If Composer cannot fetch them, sign in with `gh`/SSH keys or run `composer config --global github-oauth.github.com "$(gh auth token)"` (global config only — never commit a token). See "Sibling Packages" in `README.md` for temporarily developing against a local checkout.
- API keys (in `.env`): `OPENROUTER_API_KEY` (tiers, Decisions, embeddings), `META_API_KEY` (cheap tier primary), `FIRECRAWL_API_KEY` (curation captures). Top up OpenRouter credits before the real pilot — see §4.

## 2. Setup from a clean checkout

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite

# Panel, migrations, permissions and default roles (admin, designer, viewer)
php artisan sunrice:install --roles --no-user

npm install
npm run build
php artisan sunrice:assets

# First super-admin (yourself)
php artisan sunrice:make-admin
```

Then choose a mode:

### Offline rehearsal (no credits needed)

Set these in `.env` (note: `php artisan serve`'s built-in server does not inherit shell-exported variables, so demo flags must live in `.env`, not the shell):

```dotenv
TASTE_DEMO_MODE=true
TASTE_FAKE_AI=true
QUEUE_CONNECTION=sync
```

Demo mode is fully isolated from a real pilot: it uses its own SQLite file (`database/demo.sqlite`, override with `TASTE_DEMO_DB_DATABASE`), its own taste disk root (`storage/app/taste-demo`) and its own cache prefix. The demo database/disk are disposable — delete them any time to reset the rehearsal.

```bash
touch database/demo.sqlite
php artisan migrate --database=sqlite-demo   # or migrate with TASTE_DEMO_MODE=true in .env
php artisan taste:demo:seed   # taxonomy v1, local admin, ~120 swipeable designs, one demo project
php artisan serve
```

Log in at `/admin` with the credentials printed once by the seeder: a **random** demo password for `admin@taste-lab.local` that expires after `TASTE_DEMO_ADMIN_EXPIRES_HOURS` (default 48h). The seeder never touches an existing account, refuses to run outside demo mode or in production, and marks every seeded row `provenance=demo`. A **"Demo mode — fake AI"** badge across the admin confirms fake clients are active. `TASTE_FAKE_AI` never works in production: the app refuses to boot with it enabled in `APP_ENV=production`, and the test suite forces it off.

With `QUEUE_CONNECTION=sync`, profile generation, comment parsing and create runs execute inline — no worker needed for the rehearsal.

### Real pilot

Unset `TASTE_FAKE_AI` and `TASTE_DEMO_MODE` (or set both `false`), keep `QUEUE_CONNECTION=database`, and run a queue worker alongside the server:

```bash
php artisan taste:pilot:preflight   # must pass: no demo-provenance rows or demo accounts in this database
php artisan serve
php artisan queue:work
```

The preflight also runs automatically at boot with demo mode off and refuses to start if demo data is present. A pilot always starts from a **clean database import** (see §4) — never reuse the demo database or re-run real AI over demo-seeded rows. Build or finish the real library first (§4), then invite the pilot users (§5).

## 3. What the demo seed gives you

`php artisan taste:demo:seed` (options: `--designs=`, `--admin-email=`, `--admin-name=`, `--project-name=`, `--skip-real-captures`; `--admin-password` and `--force` are deprecated and ignored). Demo mode only — the command refuses to run outside `TASTE_DEMO_MODE`/`TASTE_FAKE_AI` or in production:

- Taxonomy v1 + sources + roles seeded.
- A new demo admin with a **random, expiring** password (printed once). If the email already exists the command refuses and changes nothing.
- ~120 **published** designs: real captures from `bakeoff/captures/` (or captures already on the demo disk) when present on disk, topped up with generated factory designs. Every design has a capture with real PNG/JPEG screenshots, measured values, fake-AI tags, and image+text embeddings — a full swipeable library with zero paid calls.
- One demo project owned by the admin.
- All seeded designs, captures and the project are marked `provenance=demo`, and the admin is flagged `is_demo` with an expiry — the pilot preflight (§2) rejects any database containing them.

## 4. After the OpenRouter top-up: finish the paid stages

If the library was captured (Firecrawl) but the paid AI steps never ran, finish them with the single command:

```bash
php artisan taste:pipeline:rerun ai --status=processing
```

Run it with `php artisan queue:work` running (or append `--sync`). It runs describe → tag → embed → quality gate for every matching design.

Start the pilot from a **clean import** — never carry demo rows into it:

- **Library was demo-seeded with fake AI:** the demo database (`database/demo.sqlite`) and demo disk (`storage/app/taste-demo`) are disposable rehearsal data. Delete them, create a fresh pilot database, migrate, and import/build the real library there. Do **not** re-run real AI with `--force` over demo-seeded rows in a pilot database: fake tags, descriptions, embeddings and synthetic designs would survive as fake evidence, and the pilot preflight will (correctly) refuse to boot on `provenance=demo` rows or the demo account anyway.

The pilot path:

- **Fresh real curation:** capture first, then the rerun command finishes the AI stages:

  ```bash
  php artisan taste:curate            # discover + capture + queue all stages
  # or, capture-only, then finish later:
  php artisan taste:capture https://example.com
  php artisan taste:pipeline:rerun ai --status=processing
  ```

Watch spend in **AI usage** (`/admin/taste/ai/usage`) and the call log (`/admin/taste/ai/calls`) while it runs; budget caps in `config/taste.php` (`TASTE_BUDGET_*`) pause jobs when hit.

### Bake-off resume

The W3 model bake-off (`docs/bakeoff.md`) is paused at Step 3 (20/30 sites labeled) pending credits. Resume it before scaling the library if you want its tagging/embedding recommendations first — every script skips completed items on resume, and `bakeoff/lib.py` enforces a hard $5 budget guard:

1. Read `docs/bakeoff.md` §6 "How to Resume Once Credits Are Topped Up".
2. Re-run the remaining Step 3 labeling, then Step 4 (descriptions + blind judge), Step 5 (Decisions tagging vs chat baseline) and Step 6 (image embeddings) via the scripts in `bakeoff/` (`label_truth.py`, `describe.py`, `tag.py`, `embed.py`).
3. Update `docs/bakeoff.md` with results and adjust `config/taste.php` tiers if the recommendation changes.

## 5. Inviting the 3 pilot users

1. In the admin, go to **Users** and create one account per pilot participant.
2. Assign roles:
   - **`designer`** for the people who will run evaluations (create projects, swipe, review profiles, run Create). This is the pilot-swiper role.
   - **`viewer`** for observers who only read projects/profiles/generations.
   - Keep **`admin`** for yourself (library, taxonomy, settings, AI logs).
3. Passwords must satisfy the strong-password policy (12+ characters, upper+lowercase, a number and a symbol) or the user is bounced to a "choose a stronger password" screen at first login. (The demo admin's generated random password also satisfies it, but demo accounts expire and must never be reused for the pilot.)
4. Each pilot user creates their own project (owner = themselves) from **Projects → New project**, with a real brief — the brief feeds the profile writer and the create engine, so a one-line brief gives thin results.

## 6. What to ask the pilot users

After each person finishes (aim: one full evaluation → profile review → one create run):

1. **Completion:** Did you finish, or quit early? Where did you get stuck, bored, or confused?
2. **Swipe feel:** Were the verdict buttons/keys/gestures obvious on desktop and phone? Did the Why chips and comment box get in the way or help? Did undo behave as expected?
3. **Confidence meter:** Did the % / "about N more" feel honest? Did you stop because it converged, because you hit "I'm done", or because you'd had enough?
4. **Profile accuracy:** Go through the review board claim by claim — which likes/dislikes are wrong or missing? Did the evidence designs support the claims?
5. **Editing:** Was drag-and-drop / chip override / strength slider discoverable? Did pinning ("This is exactly it") make sense? Did you edit the narrative?
6. **Create output:** Do the directions look like syntheses or copies of one reference? Is the trait map believable? What would you change before showing a client?
7. **Trust:** Would you use this profile for real client work? What was the single most surprising moment?

Record answers per person (name, device, duration, the 7 answers, verbatim quotes) — the Findings section below is where they land.

## 7. Telemetry to read after the pilot

All of this is in the database; tinker snippets use the app models.

**Swipe volume & completion**

```php
$session = \App\Models\Taste\EvaluationSession::find('<session_id>');
$session->status;                       // running | concluded | archived
\App\Models\Taste\Swipe::where('session_id', $session->id)->whereNull('undone_at')->count();
$session->convergence['settled_share'] ?? null;   // share of core groups settled
$session->convergence['converged'] ?? null;
```

**Time per swipe** (`dwell_ms` is recorded per swipe; skips/under-1s blurs skew it, so look at the median):

```php
$dwells = \App\Models\Taste\Swipe::where('session_id', $session->id)
    ->whereNull('undone_at')->pluck('dwell_ms')->sort()->values();
$dwells->median();
```

**Profile edits** (how much humans had to correct the model):

```php
$profile = \App\Models\Taste\Profile::find('<profile_id>');
count($profile->overrides ?? []);       // manual trait overrides
$profile->narrative_edited;             // generated text was rewritten?
count($profile->pinned_design_ids ?? []);
count($profile->excluded_design_ids ?? []);
```

**Comments parsed:** `parsed_signals` on swipes with comments — check `actionable` rate and whether groups applied (`applied_direction` non-null).

**AI spend:** **AI usage** page (`/admin/taste/ai/usage`) for cost by task/tier/model/day, or `AiCall::sum('cost_usd')` grouped by `task` in tinker.

**Create runs:** generations per project (`kind`, `status`), `clone_check['passed']` rate and warnings on directions, and direction votes (likes/dislikes on the review sheet feed back as generation swipes).

Healthy pilot signals: most sessions conclude (not quit), median dwell stabilises rather than collapsing to <1s, overrides are a handful of traits (not a rewrite), narrative edits are light, clone checks pass.

## 8. Rerunning the simulation with tuned defaults

The preference engine ships a simulation harness (SPEC §8.9): synthetic users with hidden tastes swipe a synthetic library and the report shows swipes-to-convergence, top-trait recovery and meter calibration. Use it to tune evaluation defaults **before** burning pilot participants on bad settings.

```bash
cd /home/henry/Desktop/projects/preference-engine
composer install   # the bin script needs the package's own vendor/
php bin/simulate --users=50 --seed=sim-v1 --markdown
php bin/simulate --users=50 --compare-policies --oracle   # policy comparison + noise-free ceiling
```

Useful flags: `--noise` (verdict flip rate, default 0.05), `--skips`, `--temp`, `--spec-v1` (un-tuned v0.1 defaults for before/after), `--items` (synthetic library size). The harness targets (SPEC §8.9): median swipes-to-convergence ≤ 60 and top-5 liked features recovered at ≥ 80% precision across 50 synthetic users at 5% noise.

Tuning loop:

1. Run the simulation with current defaults; note swipes-to-convergence and recovery.
2. Adjust defaults in `config/taste.php` (`TASTE_EVAL_*` env vars) or the **Settings → Taste Lab** page (DB overrides win over env). Sessions snapshot their settings at start, so only new sessions pick changes up.
3. Re-run the simulation and, if it changed materially, a quick offline rehearsal (`php artisan taste:demo:seed` + `npm run test:e2e`) before the next human session.

## 9. Verifying the flow (e2e)

```bash
# prerequisites: migrated DB + demo seed + the .env flags from §2 (offline rehearsal)
npm run test:e2e
```

Playwright drives the full flow at 1440px and 390px (login → create project → start evaluation → cold-start + round swipes with like/dislike/super-like/chip/comment/undo → finish → profile → override + pin + confirm → create run → review sheet → ZIP export) and saves screenshots to `docs/screenshots/e2e/`. Requires Chromium (`npx playwright install chromium`).

Quality checks:

```bash
composer test        # Pest suite (TASTE_FAKE_AI is forced off for tests)
composer lint        # Pint
composer analyse     # Larastan level 8
npm run build        # TypeScript + Vite
```

## 10. Findings

<!-- Real pilot findings go here. After each participant: who, device, duration,
     completed?, the §6 answers, and any telemetry anomalies from §7. -->
