<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

it('creates all SPEC section 12 tables with expected columns', function () {
    $tables = [
        'taste_sources' => ['id', 'name', 'kind', 'config', 'active', 'last_crawled_at'],
        'taste_crawl_runs' => ['id', 'source_id', 'status', 'stats', 'started_at', 'finished_at', 'error'],
        'taste_designs' => ['id', 'url', 'site_name', 'source_id', 'source_kind', 'status', 'duplicate_of_id', 'current_capture_id', 'description', 'headline_summary', 'quality', 'industry', 'notes', 'capture_failed_at', 'deleted_at'],
        'taste_design_captures' => ['id', 'design_id', 'captured_at', 'fold_path', 'full_path', 'mobile_path', 'thumb_path', 'blurhash', 'html_path', 'branding', 'measured', 'firecrawl_meta', 'full_truncated'],
        'taste_taxonomy_attributes' => ['id', 'key', 'version', 'group', 'kind', 'label', 'options', 'scale', 'jev_instructions', 'jev_criteria', 'in_preference_model', 'core', 'sort'],
        'taste_design_attributes' => ['id', 'design_id', 'capture_id', 'attribute_key', 'taxonomy_version', 'source', 'distribution', 'value', 'confidence', 'model'],
        'taste_design_embeddings' => ['id', 'design_id', 'capture_id', 'kind', 'model', 'dims', 'vector'],
        'taste_projects' => ['id', 'name', 'client_name', 'brief', 'industry', 'owner_id', 'status', 'active_session_id', 'confirmed_profile_id', 'deleted_at'],
        'taste_evaluation_sessions' => ['id', 'project_id', 'swiper_type', 'swiper_id', 'status', 'start_mode', 'start_from_profile_id', 'taxonomy_version', 'feature_space_hash', 'seed', 'posterior', 'round', 'round_queue', 'convergence', 'flags', 'settings', 'concluded_at', 'archived_at', 'archived_by', 'archived_reason'],
        'taste_profiles' => ['id', 'project_id', 'session_id', 'version', 'status', 'export', 'writer_output', 'narrative_md', 'narrative_edited', 'overrides', 'effective_weights', 'pinned_design_ids', 'excluded_design_ids', 'notes', 'confirmed_by', 'confirmed_at'],
        'taste_generations' => ['id', 'project_id', 'profile_id', 'kind', 'parent_id', 'status', 'reference_ids', 'trait_map', 'output', 'html_path', 'screenshots', 'clone_check', 'tier', 'model', 'cost_usd', 'error', 'idempotency_key', 'created_by'],
        'taste_swipes' => ['id', 'session_id', 'design_id', 'generation_id', 'round', 'position', 'verdict', 'chips', 'comment', 'parsed_signals', 'dwell_ms', 'expanded', 'viewed_mobile', 'predicted_p', 'posterior_before', 'undone_at'],
        'taste_ai_calls' => ['id', 'task', 'scope', 'tier', 'provider', 'model', 'attempt', 'success', 'error_class', 'input_tokens', 'output_tokens', 'cost_usd', 'latency_ms', 'related_type', 'related_id', 'project_id', 'uncalibrated', 'prompt_body', 'response_body'],
        'taste_settings' => ['id', 'key', 'value'],
    ];

    foreach ($tables as $table => $columns) {
        expect(Schema::hasTable($table))->toBeTrue("Expected table {$table} to exist");
        expect(Schema::hasColumns($table, $columns))->toBeTrue("Expected table {$table} to have columns: ".implode(', ', $columns));
    }

    expect(Schema::hasTable('notifications'))->toBeTrue();
});

it('rolls back and re-runs all taste migrations cleanly on SQLite', function () {
    // 15 original taste migrations + Create run-idempotency, demo-provenance, budget tables, evidence snapshots and capture-failed marker.
    $exitDown = Artisan::call('migrate:rollback', ['--step' => 20]);
    expect($exitDown)->toBe(0);

    foreach ([
        'taste_sources',
        'taste_crawl_runs',
        'taste_designs',
        'taste_design_captures',
        'taste_taxonomy_attributes',
        'taste_design_attributes',
        'taste_design_embeddings',
        'taste_projects',
        'taste_evaluation_sessions',
        'taste_profiles',
        'taste_generations',
        'taste_swipes',
        'taste_settings',
        'taste_ai_calls',
        'notifications',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeFalse("Expected {$table} to be dropped on rollback");
    }

    $exitUp = Artisan::call('migrate');
    expect($exitUp)->toBe(0);

    expect(Schema::hasTable('taste_sources'))->toBeTrue()
        ->and(Schema::hasTable('taste_swipes'))->toBeTrue()
        ->and(Schema::hasTable('taste_ai_calls'))->toBeTrue()
        ->and(Schema::hasTable('notifications'))->toBeTrue();
});
