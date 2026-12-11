# Taste Lab W3 Model Bake-off Report (Partial)

> **Status:** Paused at Step 3 (20/30 sites labeled) due to OpenRouter account credit exhaustion (`HTTP 402 Insufficient credits`: `/api/v1/credits` reports `total_credits: 30`, `total_usage: 29.96865444`, leaving `$0.0313` remaining).
> **Completed:** Step 1 (30 curated sites), Step 2 (30/30 Firecrawl captures), Step 3 (20/30 two-pass proxy ground-truth labels + `bakeoff/labels-for-owner.csv`).
> **Pending (paused until OpenRouter credits are topped up):** Step 3 remaining 10 sites, Step 4 (Descriptions + Opus blind judge), Step 5 (Tagging via Decisions API + Gemini 3.8 Flash baseline), Step 6 (Fold image embeddings).

---

## 1. Spend & Resumability Summary

- **Firecrawl captures:** 30 `/v2/scrape` calls (1 per site, 0 retries needed beyond standard single-call flow).
- **OpenRouter spend so far:**
  - Account key usage (`/api/v1/key`): **$0.7469** (`$2.2531` remaining on the `$3.00` key limit; `$0.0313` remaining on the `$30.00` account balance).
  - Logged response `usage.cost` sum in `bakeoff/results/spend.jsonl`: **$1.5552** across 43 HTTP-200 `anthropic/claude-opus-5.5` calls (23 Pass A + 20 Pass B) and 10 HTTP-402 errors.
  - **Spec note (§11.4):** Observed `usage.cost` returned inside OpenRouter chat completion payloads (`$1.5552`) was roughly 2× the net billed key usage reported by `/api/v1/key` (`$0.7469`). Budget enforcement should account for this discrepancy or periodically reconcile against OpenRouter's key/credit endpoints.
- **Hard budget guard:** `bakeoff/lib.py` enforces `HARD_BUDGET_USD = 5.00` by summing `cost_usd` in `bakeoff/results/spend.jsonl` before every OpenRouter request. Every script (`capture.py`, `label_truth.py`, `describe.py`, `tag.py`, `embed.py`) persists results per site/pass to disk and skips completed items on resume.

---

## 2. Step 1: Curated 30-Site Dataset (`bakeoff/sites.csv`)

30 live website home pages were selected across all 12 `visual_style` options in SPEC §6.3 (6 styles with 3 sites, 6 styles with 2 sites) from curated galleries (Httpster, Minimal Gallery, Godly, Land-book, Siteinspire, Awwwards).

| # | Slug | URL | Expected `visual_style` | Gallery Source |
|---|---|---|---|---|
| 1 | `snohetta` | `https://www.snohetta.com` | `minimal` | Httpster |
| 2 | `niallhodson` | `https://niallhodsonphotography.com` | `minimal` | Minimal Gallery |
| 3 | `halaska` | `https://halaska.com` | `minimal` | Minimal Gallery |
| 4 | `visualjournal` | `https://visualjournal.it` | `editorial` | Httpster |
| 5 | `itsnicethat` | `https://www.itsnicethat.com` | `editorial` | Siteinspire / Awwwards |
| 6 | `kinfolk` | `https://www.kinfolk.com` | `editorial` | Siteinspire / Minimal Gallery |
| 7 | `livesurface` | `https://www.livesurface.com` | `swiss/grid` | Httpster |
| 8 | `theindex` | `https://theindex.website` | `swiss/grid` | Httpster |
| 9 | `counterprint` | `https://www.counter-print.co.uk` | `swiss/grid` | Httpster |
| 10 | `developments` | `https://developments.media` | `brutalist` | Httpster |
| 11 | `indexspace` | `https://www.index-space.org` | `brutalist` | Httpster |
| 12 | `stripe` | `https://stripe.com` | `corporate-clean` | Land-book / Godly |
| 13 | `vercel` | `https://vercel.com` | `corporate-clean` | Land-book / Godly |
| 14 | `enode` | `https://enode.com` | `corporate-clean` | Minimal Gallery |
| 15 | `rimowa` | `https://www.rimowa.com` | `luxury` | Awwwards / Siteinspire |
| 16 | `bangolufsen` | `https://www.bang-olufsen.com` | `luxury` | Awwwards / Siteinspire |
| 17 | `figma` | `https://www.figma.com` | `playful` | Godly / Land-book |
| 18 | `notion` | `https://www.notion.com` | `playful` | Land-book |
| 19 | `linear` | `https://linear.app` | `techno/futuristic` | Godly / Land-book |
| 20 | `raycast` | `https://www.raycast.com` | `techno/futuristic` | Godly / Land-book |
| 21 | `huly` | `https://huly.io` | `techno/futuristic` | Godly |
| 22 | `ossa` | `https://ossa.wine` | `organic/natural` | Httpster |
| 23 | `patagonia` | `https://www.patagonia.com/home/` | `organic/natural` | Siteinspire |
| 24 | `poolsuite` | `https://poolsuite.net` | `retro/vintage` | Awwwards / Godly |
| 25 | `malaproject` | `https://www.malaproject.com` | `retro/vintage` | Httpster |
| 26 | `cameronsworld` | `https://www.cameronsworld.net` | `maximalist` | Awwwards / Brutalist |
| 27 | `madebynull` | `https://2022.madebynull.com` | `maximalist` | Httpster |
| 28 | `wiz` | `https://www.wiz.io` | `illustrative` | Httpster |
| 29 | `iconwerk` | `https://www.iconwerk.com` | `illustrative` | Httpster |
| 30 | `headspace` | `https://www.headspace.com` | `illustrative` | Land-book |

---

## 3. Step 2: Firecrawl Capture Results (`bakeoff/captures/manifest.json`)

All 30/30 sites captured cleanly on the first pass using a single Firecrawl v2 `/v2/scrape` request per site (`formats: ["rawHtml", "branding", {"type": "screenshot", "fullPage": true, "viewport": {"width": 1440, "height": 900}}]`, `waitFor: 2500`, plus `actions: [{"type": "screenshot", "fullPage": false, "viewport": {"width": 1440, "height": 900}}]`).

| Metric | Observed Value (30 sites) |
|---|---|
| Success rate | **30 / 30** (all HTTP 200, `has_fold_action = true`, `has_branding = true`) |
| Mean Firecrawl latency | **14.95 s / site** (min `6.40 s` `malaproject`, max `100.11 s` `raycast`) |
| Full-page captures truncated at 12,000 px | **6 / 30** (`itsnicethat`, `kinfolk`, `developments`, `stripe`, `raycast`, `cameronsworld`) |
| Fold PNG total size (`1440×900`) | **13.41 MB** (~447 KB/site) |
| Fold WebP total size (`q=82`) | **1.91 MB** (~64 KB/site; 7.0× smaller than PNG) |
| Full WebP total size (`q=82`) | **16.81 MB** (~560 KB/site) |
| `rawHtml` total size (raw → gzipped) | **28.38 MB → 4.97 MB** (5.7× reduction) |

### Engineering Finding from Capture & Decisions API Docs
- **Jev image format & dimension limits:** Per OpenRouter's Multimodal Decisions specification, `typesafe/jev-1.14` accepts **only `image/png` and `image/jpeg`** (not `image/webp`) and requires each side to be `256–1,568` px (`78,400–2,458,624` total pixels).
- Our `1440×900` fold screenshot (`1,296,000` pixels) satisfies Jev's bounds directly, but SPEC §6.4 stores screenshots as WebP. In W6 (`Curator pipeline`) and W1 (`laravel-decisions`), the app should either transcode stored `fold.webp` → JPEG/PNG in memory before calling Decisions models or retain a compact JPEG alongside WebP.

---

## 4. Step 3: Proxy Ground-Truth Reference Labels (`20 / 30` Completed)

> **Important caveat:** These reference labels are **proxy ground truth** generated by `anthropic/claude-opus-5.5` (vision) queried twice with distinct prompts, not human-labeled ground truth. Any attribute where Pass A and Pass B disagreed is marked `UNCERTAIN: A | B` in [`bakeoff/labels-for-owner.csv`](../bakeoff/labels-for-owner.csv) for manual owner review.

### 4.1 Two-Pass Prompt Design & Cost (`anthropic/claude-opus-5.5`)

- **Pass A (`temperature=0.0`):** Structured design-systems taxonomist prompt in canonical attribute order. Mean latency **4.62 s**, mean cost **$0.03447 / site** (`$34.47 / 1k` designs across the 20 completed sites).
- **Pass B (`temperature=0.3`):** Senior creative director / critic prompt requiring a brief `_impression` field and reversed attribute group ordering. Mean latency **5.90 s**, mean cost **$0.03792 / site** (`$37.92 / 1k` designs).
- **Combined two-pass cost:** **$0.07238 / site** (`$72.38 / 1k` designs).

### 4.2 Self-Consistency Agreement Across 20 Completed Sites (`id` 1–20)

#### Choice Attributes (exact option match)
| Attribute | Agree (`n=20`) | Agreement % | Disagreements (`slug: Pass A | Pass B`) |
|---|---|---|---|
| `visual_style` | 18 / 20 | 90.0% | `counterprint`: `swiss/grid \| minimal`; `figma`: `maximalist \| corporate-clean` |
| `layout` | 19 / 20 | 95.0% | `figma`: `asymmetric/broken grid \| single-column narrative` |
| `color_mode` | 19 / 20 | 95.0% | `bangolufsen`: `mixed \| dark` |
| `type_primary` | 19 / 20 | 95.0% | `itsnicethat`: `display/decorative \| sans` |
| `imagery` | 19 / 20 | 95.0% | `raycast`: `type-only \| video/motion-led` |
| `industry` | 18 / 20 | 90.0% | `theindex`: `arts_culture \| media_editorial`; `indexspace`: `other \| arts_culture` |
| **Overall Choice** | **112 / 120** | **93.3%** | |

#### Score Attributes (1–5 scale)
| Attribute | Exact Match (`n=20`) | Within ±1 | Pass A vs B MAE |
|---|---|---|---|
| `density` | 15 / 20 (75.0%) | 20 / 20 (100.0%) | 0.25 |
| `whitespace` | 18 / 20 (90.0%) | 20 / 20 (100.0%) | 0.10 |
| `color_temperature` | 16 / 20 (80.0%) | 20 / 20 (100.0%) | 0.20 |
| `saturation` | 18 / 20 (90.0%) | 20 / 20 (100.0%) | 0.10 |
| `contrast` | 17 / 20 (85.0%) | 20 / 20 (100.0%) | 0.15 |
| `type_scale` | 19 / 20 (95.0%) | 20 / 20 (100.0%) | 0.05 |
| `corners` | 16 / 20 (80.0%) | 20 / 20 (100.0%) | 0.20 |
| **Overall Score** | **119 / 140 (85.0%)** | **140 / 140 (100.0%)** | **0.15** |

#### Tag & Quality Gate Attributes (`23` Noul booleans)
- Mean Pass A / Pass B agreement across all 23 boolean attributes: **96.7%** (range `90.0%`–`100.0%`).
- `ornament_equal_card_grids`, `mood_bold`, `mood_warm`, `mood_friendly`: **90.0%** (`18/20`).
- `ornament_visible_borders`, `ornament_overlapping_elements`, `mood_calm`, `mood_serious`, `mood_premium`, `mood_raw`, `mood_experimental`: **95.0%** (`19/20`).
- Remaining 12 boolean attributes (including all 3 quality gate flags `is_finished_site`, `obstructed`, `is_high_quality`): **100.0%** (`20/20`, with 20/20 finished, 0/20 obstructed, 20/20 high quality).

### 4.3 Per-Site `visual_style` Observations (Sites 1–20)

| # | Slug | Curated Expected | Opus Pass A | Opus Pass B | Uncertain Attrs (of 36) |
|---|---|---|---|---|---|
| 1 | `snohetta` | `minimal` | `minimal` | `minimal` | 2 |
| 2 | `niallhodson` | `minimal` | `minimal` | `minimal` | 2 |
| 3 | `halaska` | `minimal` | `minimal` | `minimal` | 2 |
| 4 | `visualjournal` | `editorial` | `minimal` | `minimal` | 2 |
| 5 | `itsnicethat` | `editorial` | `editorial` | `editorial` | 4 |
| 6 | `kinfolk` | `editorial` | `editorial` | `editorial` | 0 |
| 7 | `livesurface` | `swiss/grid` | `minimal` | `minimal` | 1 |
| 8 | `theindex` | `swiss/grid` | `minimal` | `minimal` | 3 |
| 9 | `counterprint` | `swiss/grid` | `swiss/grid` | `minimal` | 2 |
| 10 | `developments` | `brutalist` | `editorial` | `editorial` | 0 |
| 11 | `indexspace` | `brutalist` | `minimal` | `minimal` | 4 |
| 12 | `stripe` | `corporate-clean` | `corporate-clean` | `corporate-clean` | 3 |
| 13 | `vercel` | `corporate-clean` | `minimal` | `minimal` | 3 |
| 14 | `enode` | `corporate-clean` | `corporate-clean` | `corporate-clean` | 1 |
| 15 | `rimowa` | `luxury` | `luxury` | `luxury` | 2 |
| 16 | `bangolufsen` | `luxury` | `luxury` | `luxury` | 2 |
| 17 | `figma` | `playful` | `maximalist` | `corporate-clean` | 5 |
| 18 | `notion` | `playful` | `corporate-clean` | `corporate-clean` | 1 |
| 19 | `linear` | `techno/futuristic` | `techno/futuristic` | `techno/futuristic` | 1 |
| 20 | `raycast` | `techno/futuristic` | `techno/futuristic` | `techno/futuristic` | 4 |

### Preliminary Spec Suggestion (from 20-site Reference Labeling)
- **`minimal` acts as a gravity well in `visual_style`:** Opus 5.5 classified 8/20 (40%) sites as `minimal` on both passes (plus 1 split), absorbing Httpster-curated `swiss/grid` sites (`livesurface`, `theindex`), `editorial` (`visualjournal`), `brutalist` (`indexspace`), and `corporate-clean` (`vercel`). Because `density` and `whitespace` already quantify minimalism continuously, `visual_style = minimal` overlaps heavily with structured grid/editorial/brutalist/clean styles and may warrant sharper disambiguation criteria—or splitting/re-framing `minimal` vs `swiss/grid` vs `brutalist`—once the remaining 10 sites and tagging models (Jev / Luna / Gemini Flash) are evaluated.

---

## 5. Pending Bake-Off Stages (Paused — Credits Required)

| Stage | Models / Scope | Status | Output File |
|---|---|---|---|
| **Step 3 (cont.)** Reference labels | `anthropic/claude-opus-5.5` (sites 21–30, 2 passes) | 20/30 done (10 remaining) | `bakeoff/results/reference_labels.json`, `bakeoff/labels-for-owner.csv` |
| **Step 4** Descriptions & blind judge | `meta/muse-ember-1.1:free`, `meta/muse-ember`, `anthropic/claude-haiku-5.5`, `google/gemini-3.8-flash`; blind judge `anthropic/claude-opus-5.5` | Pending | `bakeoff/results/describe_results.json` |
| **Step 5** Tagging & quality gate | `typesafe/jev-1.14`, `openai/gpt-6-luna-decisions` (Decisions API) vs `google/gemini-3.8-flash` (chat JSON) | Pending | `bakeoff/results/tag_results.json`, `bakeoff/results/tag_metrics.json` |
| **Step 6** Image embeddings | `google/gemini-embedding-2`, `cohere/embed-5-fast` (fold screenshots; NN style agreement & silhouette) | Pending | `bakeoff/results/embed_results.json`, `bakeoff/results/embed_metrics.json` |

*Recommendation per tier and final cost per 1,000 designs tables will be completed once Steps 4–6 run.*

---

## 6. How to Resume Once Credits Are Topped Up

1. **Top up OpenRouter credits** (at least `$3.00–$5.00` recommended; `bakeoff/lib.py` enforces a `$5.00` total hard cap in `HARD_BUDGET_USD`) or update `OPENROUTER_API_KEY` in `bakeoff/.env`.
2. **If resuming in a fresh checkout** without gitignored captures, re-run captures first (skips any already present in `bakeoff/captures/manifest.json`):
   ```bash
   python3 bakeoff/capture.py
   ```
3. **Resume Step 3** (automatically skips the 20 already-reconciled sites in `bakeoff/results/reference_labels.json` and writes updated `bakeoff/labels-for-owner.csv`):
   ```bash
   python3 bakeoff/label_truth.py --workers 4
   ```
4. **Run Step 4** (descriptions + blind Opus 5.5 judging; skips completed `(site, model)` and judge entries):
   ```bash
   python3 bakeoff/describe.py
   ```
5. **Run Step 5** (Decisions API + Gemini Flash baseline + compute top-1, MAE, Brier, calibration):
   ```bash
   python3 bakeoff/tag.py
   ```
6. **Run Step 6** (image embeddings + style-separation silhouette / 1-NN metrics):
   ```bash
   python3 bakeoff/embed.py
   ```
7. **Recompute disk-only summaries at any time** without API calls:
   ```bash
   python3 bakeoff/label_truth.py --eval-only
   python3 bakeoff/describe.py --eval-only
   python3 bakeoff/tag.py --eval-only
   python3 bakeoff/embed.py --eval-only
   ```
8. **Update `docs/bakeoff.md`** with the completed tables, cost per 1,000 designs, model recommendations per tier, and finalized taxonomy spec suggestions.
