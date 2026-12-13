<?php

declare(strict_types=1);
use App\Services\Taste\EvaluateSwipeSessionDriver;
use TasteLab\PreferenceEngine\Config\Settings;

$evalDefaults = Settings::defaults();

$nullableFloatEnv = static function (string $key, ?float $default): ?float {
    $value = env($key, $default);

    if ($value === null || $value === '') {
        return null;
    }

    return is_numeric($value) ? (float) $value : $default;
};

$nullableStringEnv = static function (string $key, ?string $default): ?string {
    $value = env($key, $default);

    return is_string($value) && $value !== '' ? $value : null;
};

// AI profile switch: `multi` (default) uses the configured provider chains;
// `ember` pins every chat/vision tier to Meta muse-ember-1.1, routes Decisions
// straight to the cheap-tier structured fallback (uncalibrated), and defers
// embeddings (Meta has no embedding model) — see TasteLab\Ai\Config\AiProfile.
$aiProfile = strtolower(trim((string) env('TASTE_AI_PROFILE', 'multi')));
$emberOnly = $aiProfile === 'ember';

return [

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Disk used for captured screenshots, gzipped HTML and generated assets.
    |
    */

    'storage' => [
        'disk' => env('TASTE_STORAGE_DISK', 'taste'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Offline Demo Mode (TASTE_FAKE_AI)
    |--------------------------------------------------------------------------
    |
    | When true, TierClient / DecisionsRunner / EmbeddingsClient are bound
    | to deterministic fake implementations (no paid model calls). Local
    | development and the pilot rehearsal only: the AI service provider
    | refuses to boot in production while this is enabled.
    |
    */

    'fake_ai' => (bool) env('TASTE_FAKE_AI', false),

    /*
    | AI profile: `multi` (default) or `ember` (TASTE_AI_PROFILE=ember).
    | Ember-only mode never calls OpenRouter: cheap/profile/create tiers run
    | on Meta muse-ember-1.1 with no fallbacks, Decisions requests go straight
    | to the cheap-tier structured fallback (uncalibrated), embeddings are
    | deferred (designs still publish; similarity/dedupe/clone-check degrade
    | gracefully), and the image tier stays off. DB settings cannot override
    | the tiers while this is on (see TasteAiConfig::sync()).
    */
    'ai_profile' => $aiProfile !== '' ? $aiProfile : 'multi',

    /*
    | Demo mode (TASTE_DEMO_MODE): the offline rehearsal runs against its
    | own SQLite database file (database/demo.sqlite), its own taste disk
    | root (storage/app/taste-demo) and its own cache prefix, so demo rows
    | and the demo admin can never leak into a real pilot database.
    | TASTE_FAKE_AI=true also implies demo mode (fake clients are demo-only).
    */
    'demo' => [
        'enabled' => (bool) env('TASTE_DEMO_MODE', false) || (bool) env('TASTE_FAKE_AI', false),
        'admin_email' => env('TASTE_DEMO_ADMIN_EMAIL', 'admin@taste-lab.local'),
        'admin_name' => env('TASTE_DEMO_ADMIN_NAME', 'Demo Admin'),
        // No default demo password: taste:demo:seed generates a random one,
        // prints it once, and the account expires (see admin_expires_hours).
        'admin_expires_hours' => (int) env('TASTE_DEMO_ADMIN_EXPIRES_HOURS', 48),
        'designs' => (int) env('TASTE_DEMO_DESIGNS', 120),
        'embedding_dims' => (int) env('TASTE_FAKE_EMBEDDING_DIMS', 32),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Providers (SPEC §11.2)
    |--------------------------------------------------------------------------
    |
    | Matches the sunrice-ai-assistant provider shape so tier/failover logic
    | stays compatible across apps.
    |
    */

    'providers' => [
        'openrouter' => [
            'key' => env('OPENROUTER_API_KEY'),
            'url' => env('OPENROUTER_API_URL', 'https://openrouter.ai/api/v1'),
        ],
        'meta' => [
            'key' => env('META_API_KEY'),
            'url' => env('META_API_URL', 'https://api.meta.ai/v1'),
        ],
        'firecrawl' => [
            'key' => env('FIRECRAWL_API_KEY'),
            'url' => env('FIRECRAWL_API_URL', 'https://api.firecrawl.dev/v2'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Firecrawl Scraper (SPEC §6.2 & §6.4)
    |--------------------------------------------------------------------------
    */

    'firecrawl' => [
        'key' => env('FIRECRAWL_API_KEY'),
        'url' => env('FIRECRAWL_API_URL', 'https://api.firecrawl.dev/v2'),
        'timeout_seconds' => (int) env('FIRECRAWL_TIMEOUT_SECONDS', 120),
        'retries' => (int) env('FIRECRAWL_RETRIES', 2),
        'retry_delay_ms' => (int) env('FIRECRAWL_RETRY_DELAY_MS', 1500),
        'credit_usd_estimate' => (float) env('FIRECRAWL_CREDIT_USD', 0.0),
        // Screenshot/asset downloads are restricted to these origins
        // (exact host or *.suffix wildcard), HTTPS + bounded redirects only.
        // Firecrawl serves scrape screenshots from
        // storage.googleapis.com/firecrawl-scrape-media/... in addition to
        // *.firecrawl.dev, so that host must be allowed or every capture
        // fails at the download step (after burning a scrape credit).
        'allowed_asset_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('FIRECRAWL_ASSET_HOSTS', 'firecrawl.dev,*.firecrawl.dev,*.firecrawl.test,storage.googleapis.com'))
        ))),
        'max_bytes' => (int) env('FIRECRAWL_MAX_BYTES', 25 * 1024 * 1024),
        'max_pixels' => (int) env('FIRECRAWL_MAX_PIXELS', 60_000_000),
        'max_redirects' => (int) env('FIRECRAWL_MAX_REDIRECTS', 3),
        // Stop capturing when remaining credits drop below this floor
        // (checked via /team/credit-usage, cached for credit_check_ttl_seconds).
        // <= 0 disables the floor. Unknown usage (API unreachable) never blocks.
        'credit_floor' => (int) env('FIRECRAWL_CREDIT_FLOOR', 400),
        'credit_check_ttl_seconds' => (int) env('FIRECRAWL_CREDIT_CHECK_TTL_SECONDS', 180),
    ],

    /*
    |--------------------------------------------------------------------------
    | Model Tiers (SPEC §11.1 – §11.2)
    |--------------------------------------------------------------------------
    */

    'tiers' => $emberOnly ? [
        // Ember-only: every tier is Meta muse-ember-1.1 with no fallbacks, so
        // a failure never burns time on OpenRouter 402s. The image tier is
        // inert (Meta has no image model; generation stays off).
        'cheap' => ['provider' => 'meta', 'model' => 'muse-ember-1.1', 'fallbacks' => []],
        'profile' => ['provider' => 'meta', 'model' => 'muse-ember-1.1', 'fallbacks' => []],
        'create' => ['provider' => 'meta', 'model' => 'muse-ember-1.1', 'fallbacks' => []],
        'image' => ['provider' => 'meta', 'model' => 'muse-ember-1.1', 'fallbacks' => []],
    ] : [
        'cheap' => [
            'provider' => env('TASTE_TIER_CHEAP_PROVIDER', 'meta'),
            'model' => env('TASTE_TIER_CHEAP_MODEL', 'muse-ember-1.1'),
            'fallbacks' => [
                ['provider' => 'openrouter', 'model' => 'meta/muse-ember-1.1:free'],
                ['provider' => 'openrouter', 'model' => 'meta/muse-ember'],
            ],
        ],
        'profile' => [
            'provider' => env('TASTE_TIER_PROFILE_PROVIDER', 'openrouter'),
            'model' => env('TASTE_TIER_PROFILE_MODEL', 'anthropic/claude-sonnet-5.5'),
            'fallbacks' => [
                ['provider' => 'openrouter', 'model' => 'openai/gpt-6.2-sol'],
                ['provider' => 'openrouter', 'model' => 'google/gemini-4-hydrogen'],
            ],
        ],
        'create' => [
            'provider' => env('TASTE_TIER_CREATE_PROVIDER', 'openrouter'),
            'model' => env('TASTE_TIER_CREATE_MODEL', 'anthropic/claude-opus-5.5'),
            'fallbacks' => [
                ['provider' => 'openrouter', 'model' => 'google/gemini-4-neon'],
                ['provider' => 'openrouter', 'model' => 'anthropic/claude-sonnet-5.5'],
            ],
        ],
        'image' => [
            'provider' => env('TASTE_TIER_IMAGE_PROVIDER', 'openrouter'),
            'model' => env('TASTE_TIER_IMAGE_MODEL', 'google/gemini-nano-banana-3'),
            'fallbacks' => [
                ['provider' => 'openrouter', 'model' => 'google/gemini-3.1-flash-image'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Decisions API & Embeddings (SPEC §11.2 – §11.3)
    |--------------------------------------------------------------------------
    */

    'decisions' => [
        // In ember-only mode DecisionsRunner skips the Decisions API entirely
        // and answers via the cheap-tier Ember structured fallback
        // (uncalibrated). These model settings only apply in `multi`.
        'ember_only' => $emberOnly,
        'model' => env('TASTE_DECISIONS_MODEL', 'typesafe/jev-1.14'),
        'fallbacks' => [
            'openai/gpt-6-luna-decisions',
        ],
        'timeout_seconds' => (int) env('TASTE_DECISIONS_TIMEOUT_SECONDS', 20),
        'cache_enabled' => (bool) env('DECISIONS_CACHE_ENABLED', true),
        'cache_ttl' => env('DECISIONS_CACHE_TTL') !== null && env('DECISIONS_CACHE_TTL') !== ''
            ? (int) env('DECISIONS_CACHE_TTL')
            : null,
    ],

    'embeddings' => [
        // Meta has no embedding model: in ember-only mode embeddings are
        // deferred (skipped, not failed) and `taste:reembed` backfills once
        // the profile returns to `multi` with OpenRouter funded.
        'enabled' => ! $emberOnly,
        'deferred_reason' => $emberOnly
            ? 'Ember-only mode (TASTE_AI_PROFILE=ember): Meta has no embedding model.'
            : null,
        'provider' => env('TASTE_EMBEDDINGS_PROVIDER', 'openrouter'),
        'model' => env('TASTE_EMBEDDINGS_MODEL', 'google/gemini-embedding-2'),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Call Timeouts, Logging & Budgets (SPEC §11.3 – §11.4)
    |--------------------------------------------------------------------------
    */

    'ai' => [
        'timeout_seconds' => (int) env('TASTE_AI_TIMEOUT_SECONDS', 60),
        // Ember-only tag calls fail fast at ~90s (instead of hanging to the
        // global timeout) so the job retry can recover. Ember profile only.
        'ember_tag_timeout_seconds' => (int) env('TASTE_EMBER_TAG_TIMEOUT_SECONDS', 90),
        'store_prompts' => (bool) env('TASTE_AI_STORE_PROMPTS', false),
        'prompt_retention_days' => (int) env('TASTE_AI_PROMPT_RETENTION_DAYS', 14),
    ],

    'budgets' => [
        'curation_monthly_usd' => (float) env('TASTE_BUDGET_CURATION_MONTHLY_USD', 50.0),
        'project_create_usd' => (float) env('TASTE_BUDGET_PROJECT_CREATE_USD', 10.0),
        'global_daily_usd' => (float) env('TASTE_BUDGET_GLOBAL_DAILY_USD', 20.0),
        // Estimated spend reserved atomically before each AI call (settled
        // with the actual cost afterwards) so concurrent jobs near a cap
        // cannot all pass before costs land. <= 0 disables reservations.
        'estimate_usd' => (float) env('TASTE_BUDGET_ESTIMATE_USD', 0.25),
        'reservation_ttl_minutes' => (int) env('TASTE_BUDGET_RESERVATION_TTL_MINUTES', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Evaluation Defaults (SPEC §8)
    |--------------------------------------------------------------------------
    */

    'evaluation' => [
        'prior_variance' => (float) env('TASTE_EVAL_PRIOR_VARIANCE', $evalDefaults->priorVariance),
        'non_core_prior_variance' => $nullableFloatEnv('TASTE_EVAL_NON_CORE_PRIOR_VARIANCE', $evalDefaults->nonCorePriorVariance),
        'bias_prior_variance' => (float) env('TASTE_EVAL_BIAS_PRIOR_VARIANCE', $evalDefaults->biasPriorVariance),
        'inherit_variance' => (float) env('TASTE_EVAL_INHERIT_VARIANCE', $evalDefaults->inheritVarianceFloor),
        'like_weight' => (float) env('TASTE_EVAL_LIKE_WEIGHT', $evalDefaults->likeWeight),
        'super_like_weight' => (float) env('TASTE_EVAL_SUPER_LIKE_WEIGHT', $evalDefaults->superLikeWeight),
        'dislike_weight' => (float) env('TASTE_EVAL_DISLIKE_WEIGHT', $evalDefaults->dislikeWeight),
        'chip_weight' => (float) env('TASTE_EVAL_CHIP_WEIGHT', $evalDefaults->chipWeight),
        'comment_weight' => (float) env('TASTE_EVAL_COMMENT_WEIGHT', $evalDefaults->commentSignalWeight),
        'comment_probability_threshold' => (float) env('TASTE_EVAL_COMMENT_THRESHOLD', $evalDefaults->commentSignalThreshold),
        'min_variance' => (float) env('TASTE_EVAL_MIN_VARIANCE', $evalDefaults->minVariance),

        'measured_clip' => (float) env('TASTE_EVAL_MEASURED_CLIP', $evalDefaults->measuredClip),
        'measured_scale' => (float) env('TASTE_EVAL_MEASURED_SCALE', $evalDefaults->measuredScale),

        'round_size' => (int) env('TASTE_EVAL_ROUND_SIZE', $evalDefaults->roundSize),
        'cold_start_size' => (int) env('TASTE_EVAL_COLD_START_SIZE', $evalDefaults->coldStartSize),
        'cold_start_min_per_style' => (int) env('TASTE_EVAL_COLD_START_MIN_PER_STYLE', $evalDefaults->coldStartMinPerOption),
        'cold_start_top_quality_share' => (float) env('TASTE_EVAL_COLD_START_TOP_QUALITY_SHARE', $evalDefaults->coldStartQualityPercentile),
        'cold_start_stratify_attribute' => $nullableStringEnv('TASTE_EVAL_COLD_START_STRATIFY_ATTRIBUTE', $evalDefaults->coldStartStratifyAttribute),

        'acquisition_strategy' => env('TASTE_EVAL_ACQUISITION_STRATEGY', 'core_information_gain'),
        'policy' => [
            'learn' => (float) env('TASTE_EVAL_POLICY_LEARN', $evalDefaults->learnShare),
            'confirm' => (float) env('TASTE_EVAL_POLICY_CONFIRM', $evalDefaults->confirmShare),
            'explore' => (float) env('TASTE_EVAL_POLICY_EXPLORE', $evalDefaults->exploreShare),
        ],
        'candidate_pool_nearest' => (int) env('TASTE_EVAL_CANDIDATE_POOL_NEAREST', $evalDefaults->candidatePoolNearest),
        'candidate_pool_random' => (int) env('TASTE_EVAL_CANDIDATE_POOL_RANDOM', $evalDefaults->candidatePoolRandom),
        'explore_clusters' => (int) env('TASTE_EVAL_EXPLORE_CLUSTERS', $evalDefaults->exploreClusterCount),
        'explore_cluster_max_iterations' => (int) env('TASTE_EVAL_EXPLORE_CLUSTER_MAX_ITERATIONS', $evalDefaults->exploreClusterMaxIterations),
        'round_max_cosine' => (float) env('TASTE_EVAL_ROUND_MAX_COSINE', $evalDefaults->diversityCosineMax),
        'confirm_every' => (int) env('TASTE_EVAL_CONFIRM_EVERY', $evalDefaults->confirmMaxGap),

        'settled_confidence' => (float) env('TASTE_EVAL_SETTLED_CONFIDENCE', $evalDefaults->settledConfidenceThreshold),
        'rolling_accuracy_window' => (int) env('TASTE_EVAL_ROLLING_ACCURACY_WINDOW', $evalDefaults->rollingAccuracyWindow),
        'min_swipes' => (int) env('TASTE_EVAL_MIN_SWIPES', $evalDefaults->minSwipes),
        'max_swipes' => (int) env('TASTE_EVAL_MAX_SWIPES', $evalDefaults->maxSwipes),
        'settled_share' => (float) env('TASTE_EVAL_SETTLED_SHARE', $evalDefaults->coreSettledShareThreshold),
        'min_accuracy' => (float) env('TASTE_EVAL_MIN_ACCURACY', $evalDefaults->rollingAccuracyThreshold),
        'neutral_mean_threshold' => (float) env('TASTE_EVAL_NEUTRAL_MEAN_THRESHOLD', $evalDefaults->neutralMeanThreshold),
        'neutral_std_threshold' => (float) env('TASTE_EVAL_NEUTRAL_STD_THRESHOLD', $evalDefaults->neutralStdThreshold),
        'mixed_taste_min_swipes' => (int) env('TASTE_EVAL_MIXED_TASTE_MIN_SWIPES', $evalDefaults->mixedTasteMinSwipes),
        'mixed_taste_max_accuracy' => (float) env('TASTE_EVAL_MIXED_TASTE_MAX_ACCURACY', $evalDefaults->mixedTasteMaxAccuracy),
        'meter_settled_weight' => (float) env('TASTE_EVAL_METER_SETTLED_WEIGHT', $evalDefaults->meterSettledWeight),
        'meter_accuracy_weight' => (float) env('TASTE_EVAL_METER_ACCURACY_WEIGHT', $evalDefaults->meterAccuracyWeight),
        'meter_max_drop' => (float) env('TASTE_EVAL_METER_MAX_DROP', $evalDefaults->meterMaxDrop),
        'skip_cluster_penalty_threshold' => (int) env('TASTE_EVAL_SKIP_CLUSTER_PENALTY_THRESHOLD', $evalDefaults->skipClusterPenaltyThreshold),
        'skip_round_meter_penalty' => (float) env('TASTE_EVAL_SKIP_ROUND_METER_PENALTY', $evalDefaults->skipRoundMeterPenalty),

        'override_default_strength' => (float) env('TASTE_EVAL_OVERRIDE_DEFAULT_STRENGTH', $evalDefaults->overrideDefaultStrength),
        'override_variance' => (float) env('TASTE_EVAL_OVERRIDE_VARIANCE', $evalDefaults->overrideVariance),
        'export_neutral_mean_threshold' => (float) env('TASTE_EVAL_EXPORT_NEUTRAL_MEAN_THRESHOLD', $evalDefaults->exportNeutralMeanThreshold),
        'export_confidence_threshold' => (float) env('TASTE_EVAL_EXPORT_CONFIDENCE_THRESHOLD', $evalDefaults->exportConfidenceThreshold),
        'strength_saturation' => (float) env('TASTE_EVAL_STRENGTH_SATURATION', $evalDefaults->strengthSaturation),

        'chips' => [
            'layout' => ['targets' => ['Layout'], 'direction' => 'verdict'],
            'typography' => ['targets' => ['Type'], 'direction' => 'verdict'],
            'colours' => ['targets' => ['Colour'], 'direction' => 'verdict'],
            'colors' => ['targets' => ['Colour'], 'direction' => 'verdict'],
            'imagery' => ['targets' => ['Imagery'], 'direction' => 'verdict'],
            'spacing' => ['targets' => ['whitespace', 'density'], 'direction' => 'verdict'],
            'mood' => ['targets' => ['Mood'], 'direction' => 'verdict'],
            'details' => ['targets' => ['Detail'], 'direction' => 'verdict'],
            'style' => ['targets' => ['Style'], 'direction' => 'verdict'],
            'shape' => ['targets' => ['Shape'], 'direction' => 'verdict'],
            'too_busy' => ['targets' => ['density', 'Detail'], 'direction' => 'negative'],
            'too_plain' => ['targets' => ['density', 'Detail'], 'direction' => 'positive'],
            'feels_dated' => ['targets' => [], 'direction' => 'none'],
            'feels_generic' => ['targets' => [], 'direction' => 'none'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Curation & Quality Thresholds (SPEC §6)
    |--------------------------------------------------------------------------
    */

    'curation' => [
        // Captures run on their own queue behind a single worker and a
        // per-minute rate limit so Firecrawl is never hit concurrently
        // (plan allows ~11 req/min; concurrent scrapes timed out / 429'd).
        'capture_queue' => env('TASTE_CURATION_CAPTURE_QUEUE', 'captures'),
        'capture_rate_per_minute' => (int) env('TASTE_CURATION_CAPTURE_RATE_PER_MINUTE', 8),
        // Stop starting new captures once this many designs are published.
        // <= 0 disables the cap.
        'published_cap' => (int) env('TASTE_CURATION_PUBLISHED_CAP', 300),
        // Cap per-design AI font-classification calls during measurement:
        // font-heavy pages (e.g. type foundries) otherwise burn dozens of
        // calls and blow the measure job timeout. Extra unknown families
        // are recorded as unresolved.
        'max_unknown_font_classifications' => (int) env('TASTE_CURATION_MAX_UNKNOWN_FONT_CLASSIFICATIONS', 8),
        'min_designs_per_visual_style' => (int) env('TASTE_CURATION_MIN_PER_STYLE', 60),
        'capture_wait_ms' => (int) env('TASTE_CURATION_CAPTURE_WAIT_MS', 2500),
        'recapture_months' => (int) env('TASTE_CURATION_RECAPTURE_MONTHS', 12),
        'full_max_height' => (int) env('TASTE_CURATION_FULL_MAX_HEIGHT', 12000),
        'mobile_max_height' => (int) env('TASTE_CURATION_MOBILE_MAX_HEIGHT', 8000),
        'thumb_width' => (int) env('TASTE_CURATION_THUMB_WIDTH', 480),
        'webp_quality' => (int) env('TASTE_CURATION_WEBP_QUALITY', 82),
        'decisions_chunk_size' => (int) env('TASTE_CURATION_DECISIONS_CHUNK_SIZE', 15),
        'per_style_noul' => (bool) env('TASTE_CURATION_PER_STYLE_NOUL', true),
        'per_style_noul_override_threshold' => (float) env('TASTE_CURATION_PER_STYLE_NOUL_THRESHOLD', 0.65),
        'quality_thresholds' => [
            'is_finished_site' => (float) env('TASTE_QUALITY_FINISHED_SITE', 0.85),
            'obstructed_max' => (float) env('TASTE_QUALITY_OBSTRUCTED_MAX', 0.30),
            'is_high_quality' => (float) env('TASTE_QUALITY_HIGH_QUALITY', 0.60),
        ],
        'reject_thresholds' => [
            'is_finished_site' => (float) env('TASTE_REJECT_FINISHED_SITE', 0.50),
            'obstructed_max' => (float) env('TASTE_REJECT_OBSTRUCTED_MAX', 0.70),
            'is_high_quality' => (float) env('TASTE_REJECT_HIGH_QUALITY', 0.30),
        ],
        'dedupe_max_cosine' => (float) env('TASTE_DEDUPE_MAX_COSINE', 0.97),
        // Hamming distance (of 64 bits) at/below which two fold screenshots are
        // treated as duplicates when no image embedding exists (ember-only).
        'perceptual_hash_max_distance' => (int) env('TASTE_DEDUPE_PERCEPTUAL_HASH_MAX_DISTANCE', 6),
        'library_per_page' => (int) env('TASTE_LIBRARY_PER_PAGE', 24),
        'similar_designs_limit' => (int) env('TASTE_SIMILAR_DESIGNS_LIMIT', 8),
        'embedding_matrix_cache_ttl_seconds' => (int) env('TASTE_EMBEDDING_MATRIX_CACHE_TTL', 3600),
        'pca_projection_cache_ttl_seconds' => (int) env('TASTE_PCA_PROJECTION_CACHE_TTL', 86400),
        'coverage_targets' => [
            'core_option' => (int) env('TASTE_COVERAGE_TARGET_CORE_OPTION', 60),
            'industry' => (int) env('TASTE_COVERAGE_TARGET_INDUSTRY', 30),
            'source' => (int) env('TASTE_COVERAGE_TARGET_SOURCE', 20),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Selection UI Defaults (SPEC §7)
    |--------------------------------------------------------------------------
    */

    'selection' => [
        'driver' => env('TASTE_SWIPE_DRIVER', EvaluateSwipeSessionDriver::class),
        'hide_source_while_swiping' => (bool) env('TASTE_SWIPE_HIDE_SOURCE', true),
        'prefetch_count' => (int) env('TASTE_SWIPE_PREFETCH_COUNT', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Create Engine Defaults (SPEC §10)
    |--------------------------------------------------------------------------
    */

    'create' => [
        'reference_count' => (int) env('TASTE_CREATE_REFERENCE_COUNT', 6),
        'reference_min_count' => (int) env('TASTE_CREATE_REFERENCE_MIN', 4),
        'reference_max_count' => (int) env('TASTE_CREATE_REFERENCE_MAX', 8),
        'reference_max_trait_share' => (float) env('TASTE_CREATE_MAX_TRAIT_SHARE', 0.25),
        'directions_count' => (int) env('TASTE_CREATE_DIRECTIONS_COUNT', 2),
        'liked_mean_threshold' => (float) env('TASTE_CREATE_LIKED_MEAN_THRESHOLD', 0.45),
        'trait_coverage_threshold' => (float) env('TASTE_CREATE_TRAIT_COVERAGE_THRESHOLD', 0.10),
        'generate_images' => (bool) env('TASTE_CREATE_GENERATE_IMAGES', false),
        // Image generation stays hidden and inert until generated assets are
        // wired into the direction HTML slots; keep this off for v1.
        'images_enabled' => (bool) env('TASTE_CREATE_IMAGES_ENABLED', false),
        'queue_connection' => env('TASTE_CREATE_QUEUE_CONNECTION', 'create'),
        'queue' => env('TASTE_CREATE_QUEUE', 'create'),
        'interrupted_after_seconds' => (int) env('TASTE_CREATE_INTERRUPTED_AFTER_SECONDS', 2100),
        'render' => [
            'fold' => ['width' => 1440, 'height' => 900],
            'full' => ['width' => 1440],
            'mobile' => ['width' => 390, 'height' => 844],
            'timeout_seconds' => (int) env('TASTE_CREATE_RENDER_TIMEOUT_SECONDS', 30),
            'max_html_bytes' => (int) env('TASTE_CREATE_MAX_HTML_BYTES', 2000000),
            'max_screenshot_bytes' => (int) env('TASTE_CREATE_MAX_SCREENSHOT_BYTES', 25000000),
            'max_width' => (int) env('TASTE_CREATE_RENDER_MAX_WIDTH', 1920),
            'max_height' => (int) env('TASTE_CREATE_RENDER_MAX_HEIGHT', 1200),
        ],
        'clone_check' => [
            'max_cosine' => (float) env('TASTE_CLONE_MAX_COSINE', 0.92),
            'max_is_near_copy' => (float) env('TASTE_CLONE_MAX_NEAR_COPY', 0.50),
            'max_layout_similarity' => (int) env('TASTE_CLONE_MAX_LAYOUT_SIMILARITY', 4),
            'library_nearest' => (int) env('TASTE_CLONE_LIBRARY_NEAREST', 5),
            'decisions_nearest' => (int) env('TASTE_CLONE_DECISIONS_NEAREST', 3),
        ],
    ],

];
