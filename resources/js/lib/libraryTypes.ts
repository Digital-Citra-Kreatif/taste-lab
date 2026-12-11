export interface SelectOption {
    value: string;
    label: string;
}

export interface LibrarySourceSummary {
    id: string;
    name: string;
    kind: string;
}

export interface QualityMetrics {
    is_finished_site?: number;
    obstructed?: number;
    is_high_quality?: number;
}

export interface SummaryTag {
    key: string;
    value: string;
    label: string;
    source: string;
}

export interface DesignCardItem {
    id: string;
    url: string;
    host: string;
    site_name: string;
    status: string;
    source: LibrarySourceSummary | null;
    source_kind: string | null;
    industry: string | null;
    industry_label: string | null;
    headline_summary: string | null;
    quality: QualityMetrics | null;
    captured_at: string | null;
    created_at: string | null;
    thumb_url: string | null;
    fold_url: string | null;
    mobile_url: string | null;
    full_url: string | null;
    blurhash: string | null;
    bg_color: string;
    summary_tags: SummaryTag[];
    density: string | null;
    has_manual_overrides: boolean;
}

export interface TaxonomyScale {
    min?: number;
    max?: number;
    min_label?: string;
    max_label?: string;
    labels?: Record<string, string>;
    unit?: string;
    type?: string;
    flags?: Record<string, number>;
    description?: string;
}

export interface TaxonomyAttributeDef {
    key: string;
    label: string;
    group: string;
    kind: 'choice' | 'score' | 'tag' | 'measured';
    options: Record<string, string> | null;
    scale: TaxonomyScale | null;
    core: boolean;
}

export interface EffectiveDesignAttribute extends TaxonomyAttributeDef {
    in_preference_model: boolean;
    effective_source: 'manual' | 'ai' | 'measured' | 'none';
    effective_value: string | null;
    effective_distribution: Record<string, number> | null;
    effective_confidence: number | null;
    has_override: boolean;
    manual: {
        value: string | null;
        distribution: Record<string, number> | null;
        updated_at: string | null;
    } | null;
    ai: {
        value: string | null;
        distribution: Record<string, number> | null;
        confidence: number | null;
        model: string | null;
    } | null;
    measured: {
        value: string | null;
    } | null;
}

export interface PaginationMeta<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
    links: Array<{
        url: string | null;
        label: string;
        active: boolean;
    }>;
}

export const STEP_LABELS: Record<string, string> = {
    all: 'Full pipeline',
    capture: 'Re-capture',
    measure: 'Re-measure',
    describe: 'Re-describe',
    tag: 'Re-tag',
    embed: 'Re-embed',
    quality_gate: 'Re-run quality gate',
};

export function formatShortDate(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return iso;
    }
    return date.toLocaleDateString(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
}

export function formatPercent(value: number | null | undefined): string {
    if (value === null || value === undefined || Number.isNaN(value)) {
        return '—';
    }
    return `${Math.round(value * 100)}%`;
}
