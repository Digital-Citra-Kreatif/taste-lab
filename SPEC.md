# Taste Lab: specification

> Working name. An internal web app for the agency: it learns a person's web design taste for a project, one design at a time, then designs from what it learned.
>
> Status: draft v1, 2026-12-11. Written to be split across many worker agents. §14 is the work breakdown, §15 the open questions.

---

## 0. How to read this spec

- **MUST / SHOULD / MAY** are used in their usual sense.
- Every section that a worker will build has a **Done when** list. A workstream is not finished until each item there is true and tested.
- Numbers marked *(default)* are config values, not constants. They live in `config/taste.php` (app) or the package config.
- When this spec and the code disagree, raise it on the item; don't silently pick one.

---

## 1. Summary

A user creates a **project** (a client job, a redesign, an internal idea), then runs an **evaluation** inside it:

1. **Curator engine.** It gathers a wide, high-quality library of real website designs, captures them, measures them and tags them against a fixed taxonomy. The library is shared by every project.
2. **Selection engine.** It shows designs one at a time, Tinder-style: like, dislike, super like, skip, with optional "why" chips and a comment.
3. **Evaluate engine.** After each swipe it updates a preference model, decides which designs to show next so it learns fastest, and decides when it knows enough. It loops back to selection until it does.
4. **Taste profile + manual review.** The AI turns the model into a readable profile. The user edits it on a like / neutral / dislike board, then confirms it.
5. **Create engine.** From the confirmed profile, the project brief and several liked references, it produces a design brief, design tokens and one or more HTML page directions. A clone check makes sure no single reference is copied.

Users can **reset** a project's evaluation. The old session is archived, not deleted. A new session can start blank or from another project's profile.

### 1.1 Goals

- Reach a confident taste profile in **30–80 swipes** (about 10 minutes).
- The profile is **explainable**: every claim points to swipes and designs that support it.
- The profile is **editable**: the user always has the last word.
- Generated designs are **syntheses**: several references, no single one dominating.
- The core logic is **reusable** outside this app (§3).

### 1.2 Non-goals (v1)

- Public sign-up, billing, multi-tenant SaaS. This is internal only.
- A full site builder. Create outputs a brief, tokens and static HTML directions, not a CMS site.
- Training our own vision models.
- Mobile apps. The web UI must work well on a phone browser, though, because swiping on a phone is natural.

---

## 2. Glossary

| Term | Meaning |
|---|---|
| **Design** | One captured website page (usually a home page) in the shared library. |
| **Capture** | The screenshots, HTML and measured data taken from a design's URL at one point in time. |
| **Attribute** | One dimension of the taxonomy, e.g. `density`, `visual_style`. |
| **Taxonomy** | The versioned set of attributes and their options/scales (§6.3). |
| **Feature vector** | A design's numeric representation for the preference model (§8.2). |
| **Embedding** | A design's vector from the embedding model, used for similarity and diversity. |
| **Project** | A container for one taste job: brief, sessions, profiles, generations. |
| **Session** | One evaluation run inside a project. Exactly one session per project is *active*. |
| **Swipe** | One verdict on one design inside a session. |
| **Round** | A batch of designs chosen together by the evaluate engine (default 10). |
| **Posterior** | The preference model's current belief: a mean and variance per feature. |
| **Profile** | A versioned, human-readable taste conclusion: numbers + narrative + overrides. |
| **Effective profile** | The posterior with the user's overrides applied. This is what Create uses. |
| **Generation** | One output of the create engine (brief, HTML direction or image). |
| **Decision model** | A model behind OpenRouter's Decisions API (Jev and others) that returns typed answers with probabilities instead of text. |

---

## 3. Architecture and packages

### 3.1 Decision

Taste Lab is a **complete Laravel web app** built on `sunrice/admin` only (no `sunrice/cms`: the app has no public site content). The admin gives login, users and roles, settings, the media library, the activity log and custom React pages. The app-specific UI (swipe screen, review board, create views) is custom Inertia + React 19 pages inside the Sunrice admin.

Two pieces of logic are general enough to be **packages from day one**. The app depends on them; they must not depend on the app.

| Package (working name) | What it is | Why it's reusable |
|---|---|---|
| **`preference-engine`** | Framework-free PHP 8.4 library: feature vectors, an online Bayesian preference model, active-learning selection, convergence, profile export. No database, no Laravel. | Any "learn what someone likes from yes/no on items" job: a Sunrice Commerce style quiz ("find your sofa style"), client onboarding questionnaires, ranking design-library picks, choosing between generated variants. |
| **`laravel-decisions`** | Laravel client for OpenRouter's Decisions API (Jev and the other decision models): typed Choice / Noul / Score / Box builders, model fallback chain, cost and usage logging, response caching. | Every project that asks narrow judgments of an LLM: Kanjo (classify proposals), web monitoring (it already uses Jev), Sunrice Commerce (review moderation, product tagging), the AI assistant's topic guard. |

Everything else stays in the app: curation pipeline, taxonomy content, persistence, UI, create engine.

**Not a package yet:** model tiers and provider failover. `sunrice-ai-assistant` already has this (`config('ai-assistant.tiers')`, `src/Agent/ModelChain.php`, `FailoverStream.php`, a direct Meta provider for `muse-ember-1.1`). Taste Lab copies that *config shape* (§11.2) so the two stay compatible. Extracting a shared `sunrice/ai-models` package is an open question (§15).

### 3.2 Repositories

| Repo | Contents |
|---|---|
| `taste-lab` | The Laravel app. |
| `preference-engine` | The PHP library. Composer path repo during development, then VCS/Packagist. |
| `laravel-decisions` | The Laravel package. Same. |

Org and final names: §15.

### 3.3 Stack

- PHP 8.4, Laravel 13, `sunrice/admin` (current minor; `sunrice/cms` is not used), Inertia, React 19, the admin's own UI components (Radix/Tailwind).
- Database: **MySQL 8 or SQLite** (whatever Sunrice defaults to). No pgvector: embeddings are stored as packed float32 BLOBs and compared in PHP (§6.6). This is fine to ~20k designs.
- Queue: database driver by default; Redis + Horizon when available. Curation is entirely queued.
- Storage: Laravel filesystem disk `taste` (local by default, S3-compatible optional). Screenshots stored as WebP.
- Headless browser for screenshots of **generated** pages: Browsershot (Puppeteer) or Playwright. Real sites are captured by Firecrawl.
- Tests: Pest 4. The preference engine gets a simulation harness (§8.9).
- LLM calls: `laravel/ai` (Laravel AI SDK) for chat/vision/image models, as in `sunrice-ai-assistant`; `laravel-decisions` for decision models; plain HTTP for embeddings if `laravel/ai` doesn't cover OpenRouter embeddings.

### 3.4 Component map

```
                  ┌─────────────── Taste Lab app ────────────────┐
 Firecrawl ──►    │ Curator pipeline (queued jobs)               │
                  │   capture → measure → describe → tag → embed │──► Design library (shared)
                  │                                              │
 User ──► Swipe UI│ Selection controller ──► Evaluate service ───┼──► preference-engine (pkg)
                  │        ▲                    │                │
                  │        └── next round ◄─────┘                │
                  │ Profile writer ─► Review board ─► Confirm    │
                  │ Create pipeline ─► brief, tokens, HTML       │
                  │        clone check (embeddings + decisions)  │
                  └───────────┬───────────────────┬──────────────┘
                              │                   │
                     laravel-decisions (pkg)   laravel/ai
                              │                   │
                              └──── OpenRouter / Meta API ────┘
```

---

## 4. Users, roles and permissions

Internal staff only, using Sunrice admin accounts.

| Role | Can |
|---|---|
| **Admin** | Everything: library curation, taxonomy, sources, model settings, budgets, all projects. |
| **Designer** | Create projects; run, reset and review evaluations; run Create; see the library (read-only); flag designs. |
| **Viewer** | Read projects, profiles and generations. |

Use Sunrice admin's permission system. Permissions: `taste.library.view`, `taste.library.manage`, `taste.taxonomy.manage`, `taste.projects.manage`, `taste.projects.view`, `taste.create.run`, `taste.settings.manage`.

**Client swiping** (a link for a client to swipe without an account) is out of v1, but the session model MUST NOT assume the swiper is a staff user: `evaluation_sessions.swiper_type` / `swiper_id` are polymorphic so a guest token can be added later.

---

## 5. Projects, sessions and reset

### 5.1 Lifecycle

```
Project: draft ──► evaluating ──► profiled ──► designing ──► done
                       ▲   │          │
                       └───┴── reset ─┘   (reset is allowed from any state except done)
```

```
Session: running ──► concluded ──► (profile confirmed)
            │            │
            └── archived ◄┘   (on reset, or when a newer session is started)
```

- A project has **at most one active session** (`running` or `concluded`, not `archived`).
- Starting an evaluation on a project with no active session creates one.
- **Reset**: the active session → `archived` (with `archived_reason`, `archived_by`), the project returns to `evaluating`, and a new session starts. Nothing is deleted. Profiles from the archived session stay, marked `superseded`.
- A user can view archived sessions (read-only) and **restore** one: the current active session is archived and the chosen one becomes active again. This undoes a mistaken reset.

### 5.2 Starting points

When a session starts, the user picks one:

| Start | Prior | First round |
|---|---|---|
| **Blank** *(default)* | Neutral prior (§8.3) | Cold-start set (§8.5.1) |
| **From an earlier project** | That project's confirmed effective profile, with inflated variance (§8.3) | Targeted round on that profile's least certain attributes, then normal |
| **Continue this project's last session** | That session's posterior | Normal rounds (used by "Refine with more swipes") |

### 5.3 Project fields

`name`, `client_name` (free text, optional), `brief` (Markdown: what is being designed, audience, must-haves, pages wanted), `industry` (taxonomy `industry` option, optional), `owner_id`, `status`, `active_session_id`, `confirmed_profile_id`, timestamps, soft deletes.

**Done when** (projects & sessions):
- Create, edit, archive (soft delete) projects.
- Start, reset, restore sessions with the rules above; at most one active session enforced in a DB transaction with a lock.
- Every state change is logged (`activity_log` or Sunrice's revision log).
- Feature tests cover reset → restore → reset, and "start from earlier project".

---

## 6. Curator engine

### 6.1 Purpose

Build and maintain a **wide, balanced, high-quality** library of real website designs, each with screenshots, measured facts, AI tags against the taxonomy, a short description and an embedding.

Width matters more than size: the evaluate engine can only learn about styles the library contains. Target for launch: **1,500–3,000 designs**, with every `visual_style` option at ≥ 60 designs *(default)*.

### 6.2 Sources

| Kind | Examples | How |
|---|---|---|
| **Galleries** | Awwwards, Godly, Land-book, Siteinspire, Lapa Ninja, One Page Love, Minimal Gallery, Httpster, Hoverstat.es | Firecrawl `map`/`scrape` of the gallery to get outbound site URLs, then capture each site. Never capture the gallery's own screenshot. |
| **Own work** | imajiner.id/portfolio, `~/Desktop/projects/design-library` | Seed list import. Tagged `source_kind = own`. |
| **Manual** | URLs pasted by an admin | Single or bulk paste. |
| **Search** | Firecrawl search ("award winning {industry} website") | Admin-triggered, to fill coverage gaps (§6.8). |

This is an internal tool; designs are reference material only, shown only to logged-in staff. The source URL and site name MUST be stored and shown on the design's detail view.

Each source is a row in `sources` with its own crawl settings and a `last_crawled_at`. A **crawl run** records what it found.

### 6.3 Taxonomy v1

The taxonomy is data (table `taxonomy_attributes`, seeded from `database/seeders/taxonomy_v1.php`), versioned (`taxonomy_version`). Each attribute has: `key`, `label`, `group`, `kind` (`choice` | `score` | `tag` | `measured`), `options` or `scale`, `jev_instructions`, `jev_criteria` (per option/level), `in_preference_model` (bool), `core` (bool, used for convergence).

Kinds map to Decisions primitives:
- `choice` → one **Choice** question; store the full probability distribution.
- `score` → one **Score** question on a 1–5 scale; store the level distribution and the probability-weighted position.
- `tag` → one **Noul** question per tag; store P(yes).
- `measured` → computed from HTML/CSS/screenshot (§6.5), no model.

| Group | Key | Kind | Options / scale | Core |
|---|---|---|---|---|
| Style | `visual_style` | choice | minimal · editorial · swiss/grid · brutalist · corporate-clean · luxury · playful · techno/futuristic · organic/natural · retro/vintage · maximalist · illustrative | ✓ |
| Layout | `layout` | choice | classic grid · asymmetric/broken grid · single-column narrative · split screen · bento/cards · full-bleed media | ✓ |
| Layout | `density` | score | 1 airy … 5 dense | ✓ |
| Layout | `whitespace` | score | 1 tight … 5 generous | |
| Colour | `color_mode` | choice | light · dark · mixed | ✓ |
| Colour | `color_temperature` | score | 1 cool … 5 warm | ✓ |
| Colour | `saturation` | score | 1 muted … 5 vivid | |
| Colour | `contrast` | score | 1 soft … 5 stark | |
| Type | `type_primary` | choice | serif · sans · mono · display/decorative · mixed | ✓ |
| Type | `type_scale` | score | 1 restrained … 5 dramatic (huge headlines) | ✓ |
| Imagery | `imagery` | choice | photography · illustration · 3D/render · type-only · product shots · video/motion-led | ✓ |
| Shape | `corners` | score | 1 sharp … 5 very rounded | |
| Detail | `ornament_*` | tag | gradients · drop shadows · grain/noise · visible borders/rules · icons in circles · pill buttons · equal card grids · stat boxes · overlapping elements · oversized numbers | |
| Mood | `mood_*` | tag | calm · bold · playful · serious · warm · premium · raw · technical · friendly · experimental | |
| Context | `industry` | choice | ~15 industries | (filter only, `in_preference_model = false`) |
| Measured | `m_palette_size`, `m_lightness`, `m_saturation`, `m_contrast_ratio`, `m_font_count`, `m_serif_share`, `m_type_ratio`, `m_page_length`, `m_section_count`, `m_image_share`, `m_motion_libs` | measured | numeric | |

**Bake-off finding (docs/bakeoff.md)**: with a strong vision model as labeller, `minimal` absorbed ~40 % of sites, including clear swiss/grid and brutalist picks. Tighten the `minimal` criteria so it applies only when no other style fits, or ask `visual_style` as Noul per style in addition to the Choice, before building the library at scale.

**Taxonomy changes**: editing options or adding an attribute bumps `taxonomy_version` and queues a re-tag of the affected attribute for every design (cached by design × attribute × version × model, §11.5). Sessions snapshot the version they started on; the preference engine handles new features appearing mid-life by treating them as prior-only.

### 6.4 Capture

Firecrawl `scrape` per URL with formats `screenshot`, `rawHtml`, `branding`, `links`, and:

| Screenshot | Viewport | Use |
|---|---|---|
| `fold` | 1440 × 900 | The swipe card; tagging; embedding. |
| `full` | 1440 wide, full page (cap 12,000 px; longer is cropped and flagged) | Expand view in the swipe UI; description. |
| `mobile` | 390 × 844, full page (cap 8,000 px) | Mobile toggle in the swipe UI. |

- Convert to WebP (quality 82) for display, generate thumbnails (480 w) and blur placeholders. **Keep a PNG or JPEG copy of the fold** (or convert on the fly): the bake-off found that Jev rejects WebP images, so every image sent to a decisions model MUST be PNG or JPEG.
- Store `rawHtml` gzipped (for measuring and the create engine's references), plus `branding` JSON as is.
- `waitFor` 2,500 ms *(default)* for JS-heavy sites. Use Firecrawl actions to dismiss cookie banners where a common selector matches; otherwise rely on the quality gate (§6.7).
- Re-capture policy: a design older than 12 months *(default)* is re-captured on demand. A re-capture creates a new `design_captures` row; the design points at its current capture. Old captures referenced by swipes are kept.

### 6.5 Measure (no model)

From `branding`, `rawHtml` and the `fold` screenshot:

- **Palette**: k-means (k = 6) on the fold screenshot pixels → dominant colours with shares; plus Firecrawl `branding` colours. Derive `m_palette_size` (colours above 3 % share), mean lightness, mean saturation (HSL/OKLCH), `m_contrast_ratio` (WCAG ratio between the two largest-share colours).
- **Fonts**: `branding` fonts + `@font-face`/`font-family` in CSS. Classify each family serif / sans / mono / display via a bundled lookup table of ~1,500 common families (Google Fonts metadata + common foundry fonts); unknown families go to a Jev Choice question over the fold screenshot with the family name as state. Derive `m_font_count`, `m_serif_share`.
- **Type scale**: largest computed heading size ÷ body size, from CSS (best effort) → `m_type_ratio`.
- **Structure**: `m_page_length` (full screenshot height), `m_section_count` (top-level `section`/landmark count, best effort), `m_image_share` (share of fold area that is image vs text/flat colour, from an edge/variance map).
- **Motion**: detect GSAP, Lottie, Three.js, Framer Motion, Locomotive, Swiper in scripts → `m_motion_libs` (bitmask + list).

Every measured value is stored with `source = measured` so the review UI can say "measured" vs "AI judged".

### 6.6 Describe, tag and embed

Per design, in this order (each step a separate queued job, idempotent, retried with backoff):

1. **Describe** (cheap tier, Ember 1.1): from the `fold` + `full` screenshots, write a 60–120 word neutral description of the design (layout, type, colour, imagery, mood, notable details), plus a one-line `headline_summary`. The prompt bans brand names and value words ("beautiful", "stunning"). Output via structured JSON.
2. **Tag** (Decisions tier, Jev): one Decisions request per design containing every `choice`, `score` and `tag` attribute as typed questions, with the `fold` screenshot and the description in `state`. Store the full distributions. One request carries many questions; split if the request exceeds the model's limits.
3. **Embed** (embedding tier): embed the `fold` screenshot (image) and the description (text) separately; store both vectors. Image vector is the one used for similarity, diversity and clone checks; text vector is for search.

Embeddings are stored as packed little-endian float32 BLOBs plus the model id and dimension. **Never mix vectors from different embedding models.** Changing the embedding model means re-embedding the whole library (an admin command with progress).

Similarity is cosine in PHP. For speed, keep an in-memory (cached) matrix of all library image vectors, rebuilt when the library changes; at 3,000 × 1,536 floats this is ~18 MB.

### 6.7 Quality gate and dedupe

Before a design is `published` (visible to evaluation):

- **Quality**: a Decisions request (Noul questions) on the fold screenshot:
  - `is_finished_site`: a finished, professionally designed website (not a parked domain, template demo, error page, login wall, or under construction).
  - `obstructed`: a cookie banner, popup or overlay covers a significant part of the first screen.
  - `is_high_quality`: a design a professional designer would consider high quality.
  Publish when `is_finished_site ≥ 0.85` and `obstructed ≤ 0.3` and `is_high_quality ≥ 0.6` *(defaults)*. Between thresholds → **review queue** for an admin. Below → `rejected` (kept, hidden).
- **Dedupe**: same normalized URL → skip. Image embedding cosine ≥ 0.97 *(default)* with an existing design → mark `duplicate_of`, hidden.
- Admins can override any status manually.

### 6.8 Coverage dashboard

An admin page showing counts per option of each core attribute (using top option, and also expected counts from probabilities), per industry and per source; highlights options below target; offers "fill gap" (runs a search-source crawl for that gap). Also shows a 2-D projection (UMAP or PCA computed in a job) of the image embeddings coloured by `visual_style`, so clusters and holes are visible.

### 6.9 Library admin

Grid with filters (any attribute, status, source, quality, date), design detail (all screenshots, measured values, AI tags with probabilities, description, similar designs, swipe stats across projects), manual tag overrides (stored as `source = manual`, they win over AI), status changes, re-run any pipeline step, bulk actions.

**Done when** (curator):
- Pipeline runs end to end from a URL list, resumable, idempotent; each step can be re-run alone.
- Taxonomy v1 seeded; re-tag on taxonomy change works.
- Quality gate, review queue and dedupe work.
- Coverage dashboard shows gaps.
- 300+ designs captured and published in a test run, with a cost report from the AI call log.

---

## 7. Selection engine (swipe UI)

### 7.1 Screen

Full-screen focus mode inside the admin (the admin chrome collapses). One design at a time.

- **Card**: the `fold` screenshot, scaled to fit, rounded only if the admin theme does. Blur placeholder while loading.
- **Expand**: tap/click or `Space` opens the full-page screenshot in a scrollable flyout (darkened background, closed with a plain X). A **Desktop / Mobile** toggle switches to the mobile capture.
- **Verdicts**: Dislike, Skip, Like, Super like.
  - Gestures: swipe left / right / up; swipe down = skip.
  - Keys: `←` dislike, `→` like, `↑` super like, `↓` skip, `C` comment, `Z` undo.
  - Buttons for each, large enough for thumbs.
- **Why chips** (optional, multi-select, shown after a verdict for 2 s or until the next action, and always reachable): Layout · Typography · Colours · Imagery · Spacing · Mood · Details · *Too busy* · *Too plain* · *Feels dated* · *Feels generic*. Chips mean "this is the reason", relative to the verdict just given.
- **Comment**: optional free text, opened with `C` or a button; does not block the flow.
- **Undo**: the last swipe only (the evaluate engine must support reverting its last update, §8.4).
- **Progress**: not a count. A **confidence meter** (0–100 %) from the evaluate engine plus "about N more" estimate.
- **Round break**: after each round, a small interstitial "Here's what we're seeing so far" with 3–5 chips (e.g. "Likes: serif headlines, warm palettes · Unsure: density"). One tap continues. This keeps users engaged and lets them correct early.
- **Done**: when converged, the screen says so and offers *See my profile* or *Keep going* (more rounds). An *I'm done* button is available any time after the minimum swipe count.
- Source names and URLs are **hidden** while swiping *(default)* to avoid brand bias; visible in the expand flyout behind a "Show source" toggle.

### 7.2 Behaviour

- Prefetch the next 3 cards' images.
- Record `dwell_ms` (card visible → verdict), whether expand / mobile was opened, chips, comment.
- Sessions resume exactly where they left off (current round and position).
- The client never decides what comes next; it asks the server for the next card and posts verdicts. The server owns the round queue.
- Optimistic UI: the next card shows immediately; the POST completes in the background with retries; failed posts block the next round, not the next card.
- Each swipe POST carries an idempotency key (`session_id:design_id`).

### 7.3 Endpoints (JSON, inside the admin's auth)

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/taste/sessions/{session}/next` | Next card (+ the 3 after, for prefetch), confidence, round info. |
| `POST` | `/taste/sessions/{session}/swipes` | `{design_id, verdict, chips[], comment?, dwell_ms, expanded, viewed_mobile}` |
| `DELETE` | `/taste/sessions/{session}/swipes/last` | Undo. |
| `POST` | `/taste/sessions/{session}/finish` | User ends early (only after min swipes). |
| `GET` | `/taste/sessions/{session}/summary` | The interstitial chips. |

**Done when** (selection):
- Works with mouse, keyboard and touch; usable on a 390 px wide phone.
- Undo, resume and the round break work; double-submits are harmless.
- Lighthouse performance ≥ 90 on the swipe page; next card appears in < 100 ms when prefetched.

---

## 8. Evaluate engine (`preference-engine` package + app service)

The heart of the app. **Plain maths, no LLM in the loop.** Decision models only turn comments into signals (§8.6).

### 8.1 Package boundary

`preference-engine` exposes (names indicative):

```php
interface Item { public function id(): string; public function features(): FeatureVector; public function embedding(): ?array; }

final class FeatureSpace      // defines feature names, groups, which are "core", scaling
final class Posterior         // mean[] and variance[] per feature; serializable to array/JSON
final class PreferenceModel   // update(Posterior, FeatureVector, Verdict, weight): Posterior; predict(Posterior, FeatureVector): Prediction
final class Selector          // nextRound(Posterior, candidates, seen, policy, rng): Item[]
final class ColdStart         // firstRound(candidates, space, size, rng): Item[]
final class Convergence       // assess(Posterior, history): ConvergenceReport
final class ProfileExporter   // export(Posterior, space, overrides): ProfileData (likes/dislikes/neutral with strengths + confidences)
```

No I/O, no framework, deterministic given a seeded RNG. The app adapts its Eloquent models to `Item` and persists `Posterior` as JSON.

### 8.2 Feature vector

For each design, built from the taxonomy at the session's `taxonomy_version`:

- `choice` attribute with k options → k features, each the option's probability (soft one-hot).
- `score` attribute → 1 feature: (expected level − 3) / 2, in [−1, 1].
- `tag` → 1 feature: P(yes) − 0.5, in [−0.5, 0.5].
- `measured` → z-scored against the library (mean/std cached), clipped to [−3, 3], then × 0.5.
- A bias feature (constant 1).

Manual tag overrides replace the AI values. Features with `in_preference_model = false` are excluded. Typical size: 60–90 features.

The embedding is **not** in the feature vector (too many dimensions for the data we have); it is used for diversity, candidate generation and "more like this" (§8.5).

### 8.3 Model

**Online Bayesian logistic regression with a diagonal Gaussian posterior**, updated by assumed density filtering (ADF / expectation propagation-style moment matching). Per swipe it costs O(features) and gives a mean and variance for every feature, which is what confidence and selection need.

- P(like | x, w) = σ(wᵀx).
- Prior: w ~ N(0, Σ₀), σ₀² = 1.5 for core features and `non_core_prior_variance` = 0.15 for non-core features *(defaults)*; bias prior N(0, 1). (Measured features scale by `0.25`; neutral thresholds in §8.7 are `|μ| ≤ 0.45`, `σ ≤ 0.68`.)
- **From an earlier project**: mean = that profile's effective weights (overrides applied, §9.4); variance = max(previous variance, σ_inherit²) with σ_inherit² = 0.5 *(default)*, so new swipes can move it.
- **Verdict → update**: like = y 1 weight 1.5; super like = y 1 weight 3.0; dislike = y 0 weight 1.5 *(defaults)*; skip = no update (recorded; ≥ 3 skips in a round lowers that round's informativeness estimate only).
- **Chips**: a chip on a like / dislike adds a *focused* extra update on that chip's feature group only (other features masked out), weight 0.5 *(default)*. "Too busy" maps to `density`/`ornament_*` with a negative direction; "Too plain" the opposite; "Feels dated" / "Feels generic" are stored and passed to the profile writer, no update.
- **Round-end & conclusion batch refit (`refit()`)**: Per-swipe updates use fast online ADF (`O(features)`). At each round end and upon session conclusion, `PreferenceModel::refit()` solves an order-invariant damped Cholesky-Newton MAP + diagonal Laplace (`1 / H_jj`) pass over all active (non-undone) swipes (`SwipeObservation`s for verdicts plus masked chip and parsed comment signals), warm-started from the online posterior, correcting correlated-attribute underfitting.
- **Undo**: store the posterior before each update (last 1 is enough; we store per swipe for auditing anyway) and restore it.
- **Dwell time** is stored but not used in v1 (open question §15).

Determinism: the same swipe sequence MUST give the same posterior.

### 8.4 Persistence of state

- `evaluation_sessions.posterior` (JSON: means, variances, feature space hash, taxonomy version) is the current state.
- Each swipe row stores `posterior_before` (JSON, compressed). This gives undo, replay and auditing.
- A **replay** command rebuilds a session's posterior from its swipes (used after a model change or bug fix).

### 8.5 Choosing what to show

Rounds of 10 *(default)*. The round is chosen when the previous one ends (and on session start). Designs already swiped in this session are never shown again. Only `published` designs are candidates.

#### 8.5.1 Cold start (blank sessions)

Round 0 has 12 designs *(default)*:
- At least 1 per `visual_style` option (top-option assignment), chosen among the top 30 % by `is_high_quality`.
- Fill the rest by **k-center greedy** on image embeddings (pick the design farthest from everything chosen so far), so the set is spread out.
- Shuffle with the session's seeded RNG.

#### 8.5.2 Later rounds

Candidate pool: all unseen published designs (or, for speed, the 400 nearest + 400 random when the library is large).

Score each candidate and fill the round by policy *(defaults)*:
- **60 % learn**: `CoreInformationGainAcquisition` *(default)*, prioritizing unsettled core features and leading contenders (`PredictiveVarianceAcquisition` and `MarginUncertaintyAcquisition` remain selectable via config).
- **25 % confirm**: highest predicted like. Keeps the experience pleasant and checks the model.
- **15 % explore**: from embedding regions (k-means clusters on the library, k = 24) the user hasn't seen at all, or has seen least.

Within a round, enforce diversity: no two designs with image cosine ≥ 0.90 *(default)*. Order the round so a "confirm" card appears at least every 4 cards.

**Targeted rounds**: the selector takes an optional `focus` (feature groups). Used for "Refine with more swipes" from the review board (§9.3) and for "from an earlier project" starts: it then weights information gain on those groups only.

### 8.6 Comments → signals (decision model)

When a swipe has a comment, a queued job sends one Decisions request:
- `state`: the comment, the verdict, the design's description and top tags, the fold screenshot.
- Questions: for each attribute group, a **Choice** `{praises, criticizes, not_mentioned}` ("What does the comment say about the typography?"), plus a Noul `is_actionable_feedback`.
- Groups with praises/criticizes P ≥ 0.7 *(default)* produce a focused update (like chips, weight 0.5) in the comment's direction.
- The parsed result is stored on the swipe (`parsed_signals`). If the job finishes after the next round was chosen, it still updates the posterior; the next round benefits.
- Free-text comments are also passed verbatim to the profile writer.

### 8.7 Convergence

`Convergence::assess` returns a report used for the meter, the "about N more" estimate and the stop decision:

- **Per core attribute group**: confidence = for a `score` feature, P(sign of w is correct) = Φ(|μ| / σ); for a `choice` group, P(the best option beats the runner-up) under the posterior. A group is **settled** when confidence ≥ 0.85 *(default)* **or** it is confidently *neutral* (|μ| small and σ small: the user doesn't care).
- **Predictive accuracy**: before each update, the model predicts the verdict; keep a rolling accuracy over the last 15 non-skip swipes.
- **Converged** when: swipes ≥ `min_swipes` (30) **and** ≥ 80 % of core groups settled **and** rolling accuracy ≥ 0.75. *(defaults)*
- **Cap**: at `max_swipes` (80) the session concludes regardless; the profile marks unsettled groups as "unclear".
- **Mixed taste**: if accuracy stays < 0.6 after 50 swipes, flag `mixed_taste`; the profile writer then looks for 2 clusters of likes (k-means on liked embeddings) and describes them as two directions instead of one.
- **Meter** = weighted mix of settled share and accuracy, monotonic smoothing so it doesn't jump backwards much.

### 8.8 Session conclusion

On convergence, cap or *I'm done*: session → `concluded`, snapshot the posterior, queue the profile writer (§9.1). The user can still *Keep going*; that reopens rounds on the same session (status back to `running`) and a new profile version is written at the next conclusion.

### 8.9 Simulation harness (MUST exist before tuning)

A CLI in the package (`bin/simulate`) and an artisan wrapper in the app:
- Create synthetic users with a hidden weight vector (random, or hand-written personas such as "editorial serif lover", "dark techno", "warm minimal").
- They swipe on the real library feature vectors with noise (logistic with temperature, plus 5 % random flips and 5 % skips).
- Report: swipes to convergence, accuracy of recovered top likes/dislikes vs truth, per-policy comparison, calibration of the confidence meter.
- CI runs a small fixed-seed simulation and fails if mean swipes-to-convergence or recovery accuracy regress beyond a threshold.

This is how defaults in §8 get tuned, without needing humans.

**Done when** (evaluate):
- The package has unit tests for update, undo, prediction, selection constraints, convergence, export; 90 %+ line coverage.
- Simulation: across 50 synthetic users with 5 % noise, median swipes to convergence ≤ 60 and top-5 liked features recovered with ≥ 80 % precision.
- App service integrates it: rounds, comments, undo, replay command.

---

## 9. Taste profile and manual review

### 9.1 Profile writer

Input (assembled by the app, not by the model):
- `ProfileExporter` output: per feature group, direction, strength (|μ| scaled), confidence; settled/unclear/neutral flags.
- Up to 8 most-liked designs (super likes first, then highest posterior like) and 5 most-disliked, as fold thumbnails + their descriptions and tags.
- All chips counts, all comments with their verdicts, `mixed_taste` clusters if any.
- Project brief.

Model: the *profile* tier (§11). Output MUST be JSON matching a schema (validated; one retry with the validation errors, then fail over):

```json
{
  "summary": "One or two sentences.",
  "directions": [ { "name": "Warm editorial", "share": 1.0 } ],
  "likes":    [ { "attribute": "type_primary", "value": "serif", "strength": 0.8, "confidence": 0.92, "why": "…", "evidence": ["design-id", "…"] } ],
  "dislikes": [ … same shape … ],
  "neutral":  [ { "attribute": "corners", "note": "Doesn't seem to matter" } ],
  "unclear":  [ { "attribute": "density", "note": "Mixed signals" } ],
  "tensions": [ "Likes dramatic type scale but dislikes busy layouts" ],
  "tokens_direction": { "type": "…", "palette": "…", "spacing": "…", "radius": "…", "imagery": "…" },
  "do": [ "…" ],
  "dont": [ "…" ],
  "narrative_md": "3–6 short paragraphs for humans."
}
```

**Grounding rules**, checked in code after the model answers:
- Every `likes`/`dislikes` item's `attribute` must exist in the exporter's input and its direction must match; `confidence` is copied from the exporter, not trusted from the model.
- `evidence` ids must be designs from this session with the matching verdict.
- Items failing a rule are dropped and logged; if more than 20 % are dropped, retry once, then fail over.

### 9.2 Review board

A page per profile version:

- **Three columns: Like · Neutral · Dislike.** Each attribute value is a chip with a strength bar and a confidence dot (solid = settled, hollow = unclear). Drag between columns to override. Click a chip to set strength (slider) or open its evidence (the designs behind it).
- **Moodboard**: the liked designs in a masonry grid. Remove one (counts as a correction: a focused dislike update with weight 0.5 is *not* applied automatically; it's stored as an override "exclude this reference"), or pin one as **"This is exactly it"** (strong reference for Create).
- **Narrative**: the generated text, editable (Markdown). Edits are stored; regenerating asks before replacing edited text.
- **Notes**: free text for the designer.
- **Unclear list** with a *Refine these* button.

### 9.3 Actions

- **Refine with more swipes**: continue the session with a targeted round (§8.5.2 `focus`) on unclear attributes and any attribute the user moved. Overrides stay.
- **Regenerate text**: re-run the writer on the current effective profile.
- **Confirm profile**: locks this version (`confirmed`), sets `projects.confirmed_profile_id`, project → `profiled`. Later edits create a new version (copy-on-write) with a diff view against the confirmed one.

### 9.4 Effective profile

`effective = posterior ⊕ overrides`:
- Moving a chip to Like/Dislike sets that feature's mean to ± the chip's strength (default 1.0) and variance to a small value (0.05): the user's word is certain.
- Moving to Neutral sets mean 0, variance small.
- Strength slider sets |mean|.
- Excluded references are removed from Create's reference pool; pinned ones are forced in.

This effective weight vector is what "start from an earlier project" inherits (§5.2) and what Create reads.

**Done when** (profile & review):
- Writer output validated and grounded as above, with tests using recorded model responses.
- Board supports drag, strength, evidence, moodboard pin/exclude, narrative edit, refine, confirm, version diff.
- Effective profile computation has unit tests.

---

## 10. Create engine

Lessons from the design-library work apply directly: designs built from text-only style names come out generic, and designs built from one reference come out as clones. Create MUST synthesize from several real references and prove it.

### 10.1 Inputs

Confirmed effective profile, project brief (and pages wanted), reference pool (liked designs minus excluded, plus pinned), the references' captures (screenshots, measured values, `branding`, gzipped HTML).

### 10.2 Steps

1. **Reference set**: pick 4–8 references *(default 6)* that together cover the most liked traits, by greedy set cover on liked features, with pinned references forced in. Constraint: no single reference may supply more than 25 % *(default)* of the covered traits.
2. **Trait map**: for each liked trait, which reference(s) exhibit it best (highest feature value among the set). Each trait cites ≥ 1 reference; each reference is cited for ≤ 25 % of traits. This map is shown to the user and passed to the model.
3. **Brief + tokens** (*create* tier): JSON with: concept (2–3 sentences), section plan from the project brief, typography (families from Google Fonts or the references' measured fonts, sizes, scale ratio), palette (hex + roles), spacing scale, radius, imagery direction, motion notes, explicit **bans** (from dislikes, e.g. "no equal card grids, no stat boxes, no pill buttons"), and the trait map. Validated like §9.1.
4. **Page directions** (*create* tier): 2 directions *(default)*, each a single static HTML file with inline CSS (no framework), real copy derived from the brief (no lorem ipsum), images as placeholders or generated (step 5). Each direction states which traits it leans on.
5. **Images** (*image* tier, optional per run): hero and key section images from prompts derived from the imagery direction.
6. **Render** each direction to screenshots (Browsershot) at the same viewports as captures.
7. **Clone check** (§10.3). Failures are regenerated once with the failing reference named in the instructions; a second failure is shown to the user with the warning.
8. **Review sheet**: per direction, the screenshot next to its trait map with small reference thumbnails ("type scale from A, palette from C, grid from D"), and the clone check results.

### 10.3 Clone check

For each direction's fold screenshot:
- Image embedding cosine vs **every** reference's fold, and vs the whole library's nearest 5. Fail if any ≥ 0.92 *(default)*.
- For the 3 nearest references, a Decisions request with both screenshots: Noul `is_near_copy` ("Page A copies page B's layout and visual style so closely that it would read as the same site") and Score `layout_similarity` (1–5). Fail if `is_near_copy ≥ 0.5` or `layout_similarity ≥ 4`.
- Store all numbers on the generation.

### 10.4 Feedback loop

Directions can be liked / disliked on the review sheet. These count as swipes in a special `generation` round of the active session (they are designs too, with features from tagging the rendered screenshot), so the profile keeps learning. A new Create run uses the updated profile.

### 10.5 Exports

- Download a direction as a ZIP (HTML + images).
- Download tokens as JSON (W3C design tokens format) and as CSS custom properties.
- Copy the brief as Markdown.
- (Later) Send to Google Stitch / Figma / a Sunrice starter: open question §15.

**Done when** (create):
- End to end from a confirmed profile to 2 directions with screenshots, trait maps and clone checks.
- Reference cap and trait map rules enforced in code with tests.
- Clone check catches a deliberately copied reference in a test fixture.

---

## 11. Models and AI calls

### 11.1 Tasks and models

Prices are OpenRouter list prices per million tokens (input / output) on 2026-12-11; they change, so the app reads costs from responses (`usage.cost`), never from this table.

| Tier key | Used for | Primary | Fallbacks (in order) |
|---|---|---|---|
| `cheap` | Design descriptions (§6.6), comment JSON fallback, short summaries for the round break | **Ember 1.1**: `muse-ember-1.1` on Meta's API (`META_API_KEY`) | `meta/muse-ember-1.1:free` on OpenRouter (rate limited, dev use) → `meta/muse-ember` (1.0, paid, $0.10 / $0.50) |
| `decisions` | Tagging (§6.6), quality gate (§6.7), font fallback (§6.5), comment parsing (§8.6), clone check (§10.3), tagging rendered directions (§10.4) | `typesafe/jev-1.14` via Decisions API ($0.042 in, output free) | `openai/gpt-6-luna-decisions` (same API) → `cheap` tier with JSON output and a schema mapping (last resort; no calibrated probabilities, flagged as such) |
| `embed` | Image + text embeddings | `google/gemini-embedding-2` ($0.20) | **None at request time.** Switching model = full re-embed (admin command). Candidate replacement: `cohere/embed-5-fast`. |
| `profile` | Profile writer (§9.1) | `anthropic/claude-sonnet-5.5` ($2 / $10) | `openai/gpt-6.2-sol` → `google/gemini-4-hydrogen` |
| `create` | Brief, tokens, HTML directions (§10.2) | `anthropic/claude-opus-5.5` ($4 / $20) | `google/gemini-4-neon` → `anthropic/claude-sonnet-5.5` |
| `image` | Generated imagery (§10.2 step 5) | `google/gemini-nano-banana-3` | `google/gemini-3.1-flash-image` |

Notes:
- Offline jobs (curation) SHOULD use a model's `:batch` variant when one exists.
- Jev's image input and Box are marked *early* by TypeSafe; the request format may change. `laravel-decisions` MUST isolate the wire format so a change is a one-file fix.
- These choices are from the model list, prices and input types, **not yet tested on design screenshots**. Workstream W3 runs a bake-off (§14) before the library is built at scale.

### 11.2 Config shape

Same shape as `sunrice-ai-assistant`'s `tiers`, so the two can later share a package:

```php
// config/taste.php
'providers' => [
    'openrouter' => ['key' => env('OPENROUTER_API_KEY'), 'url' => 'https://openrouter.ai/api/v1'],
    'meta'       => ['key' => env('META_API_KEY'), 'url' => env('META_API_URL', 'https://api.meta.ai/v1')],
],
'tiers' => [
    'cheap' => [
        'provider' => 'meta', 'model' => 'muse-ember-1.1',
        'fallbacks' => [
            ['provider' => 'openrouter', 'model' => 'meta/muse-ember-1.1:free'],
            ['provider' => 'openrouter', 'model' => 'meta/muse-ember'],
        ],
    ],
    'profile' => [ 'provider' => 'openrouter', 'model' => 'anthropic/claude-sonnet-5.5', 'fallbacks' => [ ... ] ],
    'create'  => [ ... ],
    'image'   => [ ... ],
],
'decisions' => [ 'model' => 'typesafe/jev-1.14', 'fallbacks' => ['openai/gpt-6-luna-decisions'] ],
'embeddings' => [ 'provider' => 'openrouter', 'model' => 'google/gemini-embedding-2' ],
```

Users never see model names in the UI; settings show tier labels. Admins edit tiers in a settings page that writes to the DB-backed settings (env is the default).

### 11.3 Failover rules

Fail over on: connection error, timeout (config, default 60 s; 20 s for decisions), HTTP 429, 5xx, 402/insufficient credit, and schema-invalid output after one repair retry. Do **not** fail over on 4xx caused by our request (400/422): log and fail the job. Each attempt is logged.

### 11.4 Logging and budgets

Table `ai_calls`: task, tier, provider, model, attempt, success, error class, input/output tokens, `cost_usd` (from the response), latency, related model (morph: design, swipe, profile, generation), created_at. No prompt bodies by default (config flag to store them for debugging, auto-pruned after 14 days).

Budgets *(defaults)*: curation monthly cap $50, per-project create cap $10, global daily cap $20. When a cap is hit, queued jobs pause and an admin notification fires. An **AI usage** page (like the AI assistant's) shows spend per task, tier, model and day.

### 11.5 Caching

Decisions results are cached by hash(model, questions, state) forever (they are deterministic enough and cheap to keep). Tag results are additionally keyed by `taxonomy_version`. Descriptions and embeddings are keyed by capture id + model.

### 11.6 Rough cost

- Curating 2,000 designs: describe ≈ $2–6 (Ember), tag + quality ≈ < $1 (Jev), embed ≈ $1. **Under $10.**
- One evaluation (80 swipes, 10 comments) + profile: **≈ $0.05–0.10.**
- One Create run (2 directions + clone checks, no images): **≈ $0.50–1.50**; images add ≈ $0.10–0.30 each.

---

## 12. Data model

Prefix tables `taste_` in the app. Package code never touches tables. All tables have `id` (ULID), `created_at`, `updated_at` unless noted.

| Table | Key columns |
|---|---|
| `taste_sources` | `name`, `kind` (gallery/own/manual/search), `config` JSON, `active`, `last_crawled_at` |
| `taste_crawl_runs` | `source_id`, `status`, `stats` JSON, `started_at`, `finished_at`, `error` |
| `taste_designs` | `url` (unique normalized), `site_name`, `source_id`, `source_kind`, `status` (pending/processing/review/published/rejected/duplicate), `duplicate_of_id`, `current_capture_id`, `description`, `headline_summary`, `quality` JSON, `industry`, `notes`, soft deletes |
| `taste_design_captures` | `design_id`, `captured_at`, `fold_path`, `full_path`, `mobile_path`, `thumb_path`, `blurhash`, `html_path` (gz), `branding` JSON, `measured` JSON, `firecrawl_meta` JSON, `full_truncated` bool |
| `taste_taxonomy_attributes` | `key` (unique per version), `version`, `group`, `kind`, `label`, `options` JSON, `scale` JSON, `jev_instructions`, `jev_criteria` JSON, `in_preference_model`, `core`, `sort` |
| `taste_design_attributes` | `design_id`, `capture_id`, `attribute_key`, `taxonomy_version`, `source` (ai/measured/manual), `distribution` JSON, `value` (top option or expected score), `confidence`, `model`; unique(design_id, attribute_key, taxonomy_version, source) |
| `taste_design_embeddings` | `design_id`, `capture_id`, `kind` (image/text), `model`, `dims`, `vector` BLOB; unique(design_id, kind, model) |
| `taste_projects` | §5.3 fields |
| `taste_evaluation_sessions` | `project_id`, `swiper_type`, `swiper_id`, `status`, `start_mode` (blank/from_project/continue), `start_from_profile_id`, `taxonomy_version`, `feature_space_hash`, `seed`, `posterior` JSON, `round`, `round_queue` JSON, `convergence` JSON, `flags` JSON (mixed_taste…), `settings` JSON (snapshot of defaults), `concluded_at`, `archived_at`, `archived_by`, `archived_reason` |
| `taste_swipes` | `session_id`, `design_id` (nullable), `generation_id` (nullable), `round`, `position`, `verdict` (like/super_like/dislike/skip), `chips` JSON, `comment`, `parsed_signals` JSON, `dwell_ms`, `expanded`, `viewed_mobile`, `predicted_p`, `posterior_before` (compressed JSON), `undone_at`; unique(session_id, design_id) where not undone |
| `taste_profiles` | `project_id`, `session_id`, `version`, `status` (draft/confirmed/superseded), `export` JSON (ProfileExporter), `writer_output` JSON, `narrative_md`, `narrative_edited` bool, `overrides` JSON, `effective_weights` JSON, `pinned_design_ids` JSON, `excluded_design_ids` JSON, `notes`, `confirmed_by`, `confirmed_at` |
| `taste_generations` | `project_id`, `profile_id`, `kind` (brief/direction/image), `parent_id`, `status`, `reference_ids` JSON, `trait_map` JSON, `output` JSON, `html_path`, `screenshots` JSON, `clone_check` JSON, `tier`, `model`, `cost_usd`, `error` |
| `taste_ai_calls` | §11.4 |
| `taste_settings` | key/value overrides of config (or Sunrice settings) |

Indexes: `designs(status)`, `design_attributes(attribute_key, value)`, `swipes(session_id, round, position)`, `sessions(project_id, status)`.

---

## 13. Pages (admin navigation)

- **Projects** (list, create) → **Project** (overview tabs: Brief · Evaluation · Profile · Create · History).
  - **Evaluation**: start / resume / reset / restore; session history.
  - **Swipe** (full-screen, §7).
  - **Profile**: review board (§9.2), versions.
  - **Create**: runs, directions, review sheets, exports.
- **Library** (admin/designer read): grid, design detail, review queue, coverage dashboard, sources & crawl runs.
- **Taxonomy** (admin).
- **AI assistant-style sub-menus**: **AI usage** and **AI call log** (admin).
- **Settings** (admin): tiers, budgets, evaluation defaults (§8), quality thresholds.

UI rules (agency preferences that apply here too): flyouts darken the background; popups close with a plain X; no decorative "AI template" look (equal card grids, stat boxes, icon circles, gradients) in the app UI itself.

---

## 14. Work breakdown for worker agents

Each workstream is sized for one worker. Dependencies are listed; anything without a dependency can start in parallel. Every worker owns its pull request until it's ready to merge (checks green, review asks answered).

| # | Workstream | Depends on | Delivers |
|---|---|---|---|
| **W0** | **App skeleton**: Laravel 13 + `sunrice/admin` install (no cms), `config/taste.php`, permissions, empty nav entries, CI (Pint, Larastan, Pest), Composer path repos for the two packages | – | Running app with login and empty pages |
| **W1** | **`laravel-decisions` package**: Choice/Noul/Score/Box builders, image state, Decisions API + fallback chain, caching, cost logging hook, tests with recorded fixtures, README | – | Tagged v0.1 |
| **W2** | **`preference-engine` package**: §8.1–8.7 + simulation harness §8.9 | – | Tagged v0.1 with simulation report |
| **W3** | **Model bake-off**: 30 designs (mixed styles) captured by Firecrawl; run describe on Ember 1.1 vs Haiku 5.5 vs Gemini 3.8 Flash; run tagging on Jev vs gpt-6-luna-decisions; one designer labels the 30 by hand; report accuracy and cost | W1 (can start with raw HTTP) | `docs/bakeoff.md` with a recommendation; config updated |
| **W4** | **Data model + taxonomy**: migrations for §12, Eloquent models, taxonomy v1 seeder, factories | W0 | Migrations and seed |
| **W5** | **AI tiers + call log + budgets** (§11.2–11.4), AI usage page | W0, W4 | Tier service with failover, usage page |
| **W6** | **Curator pipeline**: sources, Firecrawl capture, measure, describe, tag, embed, quality gate, dedupe, re-tag on taxonomy change (§6.2–6.7) | W1, W4, W5 | 300+ designs published in a test run |
| **W7** | **Library admin + coverage dashboard** (§6.8–6.9) | W4 (UI can use factories before W6 lands) | Pages |
| **W8** | **Projects & sessions** (§5): lifecycle, reset/restore, start modes | W4 | Pages + feature tests |
| **W9** | **Evaluate service** in the app: adapters to `preference-engine`, rounds, comment parsing job, undo, replay command, convergence wiring | W2, W4, W8 | Service + API endpoints §7.3 |
| **W10** | **Swipe UI** (§7) | W9 endpoints (can mock first) | Page |
| **W11** | **Profile writer + review board** (§9) | W5, W9 | Pages + grounding tests |
| **W12** | **Create engine** (§10): reference set, trait map, brief/tokens, directions, render, clone check, review sheet, exports | W5, W6 (embeddings), W11 | Pages + tests |
| **W13** | **Pilot**: 3 internal people run real evaluations on the seeded library; collect feedback; tune defaults with the simulation | W6, W10, W11 | `docs/pilot.md` with findings and tuned defaults |

Suggested waves:
1. **Wave 1 (parallel):** W0, W1, W2.
2. **Wave 2:** W3, W4, W5, then W6, W7, W8 in parallel.
3. **Wave 3:** W9 → W10 and W11 in parallel.
4. **Wave 4:** W12, then W13.

Rules for every workstream:
- Follow this spec; propose changes on the item instead of diverging.
- Config values marked *(default)* go in config, never hard-coded.
- No real API calls in tests: record fixtures once, replay them.
- Each PR updates the relevant README/docs section.

---

## 15. Open questions for the owner

Items marked *Interim* were decided by the coordinating agent while the owner was away (2026-12-12); the owner may override any of them.

1. ~~**Names**~~ **Decided 2026-12-12:** keep Taste Lab, `preference-engine` and `laravel-decisions`; repos are private under `Digital-Citra-Kreatif`.
2. **Shared AI tiers package**: extract the tier/failover/Meta-provider code from `sunrice-ai-assistant` into a `sunrice/ai-models` package now (both apps use it), or copy the config shape now and extract later? *(Recommended: later, after Taste Lab's W5 proves the shape.)* *Interim: later.*
3. ~~**Client swiping**~~ **Decided 2026-12-12: yes, plan for it in v2.** Clients swipe through a signed, expiring share link without an account. Design implications to keep now: the swipe screen and its JSON endpoints must not depend on admin-only layout or the admin user (the `SwipeSessionDriver` boundary already isolates the logic); a session records who swiped (staff user or invited guest); a guest sees no library metadata, profile or admin navigation; the project owner reviews the client's profile on the review board as usual.
4. **Section-level swiping**: v2 idea: crop hero / navigation / cards / footer from captures (Jev Box can locate them) and swipe on sections for sharper signals. In or out of the roadmap? *Interim: roadmap v2, not v1.*
5. **Dwell time**: use it as a weak signal (long look before a like = stronger like)? Off in v1. *Interim: stays off in v1; telemetry records it so it can be tested later.*
6. **Create outputs**: is static HTML enough, or should a direction also export to a Sunrice starter, Google Stitch or Figma? *Interim: static HTML + tokens in v1; Sunrice starter export is the first v2 candidate.*
7. **Library size and refresh**: is 1,500–3,000 designs at launch right, and should the library refresh monthly from the galleries automatically? *Interim: start with what credits allow (300+ for the pilot), aim for 1,500–3,000; monthly refresh after the pilot.*
8. **Hosting**: local Herd/Valet for internal use, or a server so the team can use it from anywhere? *Interim: local for the pilot; decide on a server after it.*
