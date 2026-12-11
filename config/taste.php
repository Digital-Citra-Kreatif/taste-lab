<?php

declare(strict_types=1);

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
    ],

    /*
    |--------------------------------------------------------------------------
    | Model Tiers (SPEC §11.1 – §11.2)
    |--------------------------------------------------------------------------
    */

    'tiers' => [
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
        'store_prompts' => (bool) env('TASTE_AI_STORE_PROMPTS', false),
        'prompt_retention_days' => (int) env('TASTE_AI_PROMPT_RETENTION_DAYS', 14),
    ],

    'budgets' => [
        'curation_monthly_usd' => (float) env('TASTE_BUDGET_CURATION_MONTHLY_USD', 50.0),
        'project_create_usd' => (float) env('TASTE_BUDGET_PROJECT_CREATE_USD', 10.0),
        'global_daily_usd' => (float) env('TASTE_BUDGET_GLOBAL_DAILY_USD', 20.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Evaluation Defaults (SPEC §8)
    |--------------------------------------------------------------------------
    */

    'evaluation' => [
        'prior_variance' => (float) env('TASTE_EVAL_PRIOR_VARIANCE', 1.0),
        'inherit_variance' => (float) env('TASTE_EVAL_INHERIT_VARIANCE', 0.5),
        'chip_weight' => (float) env('TASTE_EVAL_CHIP_WEIGHT', 0.5),
        'comment_weight' => (float) env('TASTE_EVAL_COMMENT_WEIGHT', 0.5),
        'comment_probability_threshold' => (float) env('TASTE_EVAL_COMMENT_THRESHOLD', 0.7),

        'round_size' => (int) env('TASTE_EVAL_ROUND_SIZE', 10),
        'cold_start_size' => (int) env('TASTE_EVAL_COLD_START_SIZE', 24),
        'cold_start_min_per_style' => (int) env('TASTE_EVAL_COLD_START_MIN_PER_STYLE', 2),
        'cold_start_top_quality_share' => (float) env('TASTE_EVAL_COLD_START_TOP_QUALITY_SHARE', 0.30),

        'policy' => [
            'learn' => (float) env('TASTE_EVAL_POLICY_LEARN', 0.60),
            'confirm' => (float) env('TASTE_EVAL_POLICY_CONFIRM', 0.25),
            'explore' => (float) env('TASTE_EVAL_POLICY_EXPLORE', 0.15),
        ],
        'explore_clusters' => (int) env('TASTE_EVAL_EXPLORE_CLUSTERS', 24),
        'round_max_cosine' => (float) env('TASTE_EVAL_ROUND_MAX_COSINE', 0.90),
        'confirm_every' => (int) env('TASTE_EVAL_CONFIRM_EVERY', 4),

        'settled_confidence' => (float) env('TASTE_EVAL_SETTLED_CONFIDENCE', 0.85),
        'rolling_accuracy_window' => (int) env('TASTE_EVAL_ROLLING_ACCURACY_WINDOW', 15),
        'min_swipes' => (int) env('TASTE_EVAL_MIN_SWIPES', 30),
        'max_swipes' => (int) env('TASTE_EVAL_MAX_SWIPES', 80),
        'settled_share' => (float) env('TASTE_EVAL_SETTLED_SHARE', 0.80),
        'min_accuracy' => (float) env('TASTE_EVAL_MIN_ACCURACY', 0.75),
        'mixed_taste_min_swipes' => (int) env('TASTE_EVAL_MIXED_TASTE_MIN_SWIPES', 50),
        'mixed_taste_max_accuracy' => (float) env('TASTE_EVAL_MIXED_TASTE_MAX_ACCURACY', 0.60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Curation & Quality Thresholds (SPEC §6)
    |--------------------------------------------------------------------------
    */

    'curation' => [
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
        'reference_max_trait_share' => (float) env('TASTE_CREATE_MAX_TRAIT_SHARE', 0.25),
        'directions_count' => (int) env('TASTE_CREATE_DIRECTIONS_COUNT', 2),
        'clone_check' => [
            'max_cosine' => (float) env('TASTE_CLONE_MAX_COSINE', 0.92),
            'max_is_near_copy' => (float) env('TASTE_CLONE_MAX_NEAR_COPY', 0.50),
            'max_layout_similarity' => (int) env('TASTE_CLONE_MAX_LAYOUT_SIMILARITY', 4),
        ],
    ],

];
