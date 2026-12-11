export type SwipeVerdict = 'like' | 'super_like' | 'dislike' | 'skip';

export type SwipeWhyChipKey =
    | 'layout'
    | 'typography'
    | 'colours'
    | 'imagery'
    | 'spacing'
    | 'mood'
    | 'details'
    | 'too_busy'
    | 'too_plain'
    | 'feels_dated'
    | 'feels_generic';

export interface SwipeWhyChipOption {
    key: SwipeWhyChipKey;
    label: string;
    category: 'aspect' | 'critique';
}

export interface SwipeCardSource {
    site_name: string | null;
    url: string;
    source_name: string | null;
    industry: string | null;
}

export interface SwipeCard {
    design_id: string;
    capture_id: string | null;
    fold_url: string | null;
    full_url: string | null;
    mobile_url: string | null;
    thumb_url: string | null;
    blurhash: string | null;
    full_truncated: boolean;
    headline_summary: string | null;
    source: SwipeCardSource;
}

export interface SwipeRoundInfo {
    round: number;
    position: number;
    round_size: number;
    remaining_in_round: number;
    round_complete: boolean;
    total_swipes: number;
    min_swipes: number;
    max_swipes: number;
}

export interface SwipeConfidenceInfo {
    confidence: number;
    percent: number;
    estimated_remaining: number | null;
    settled_groups: number;
    total_core_groups: number;
    rolling_accuracy: number | null;
    converged: boolean;
    reached_cap: boolean;
    mixed_taste: boolean;
}

export interface SwipeSummaryChip {
    kind: 'like' | 'dislike' | 'unclear' | 'note';
    label: string;
    detail: string | null;
}

export interface SwipeSummary {
    round: number;
    total_swipes: number;
    headline: string;
    chips: SwipeSummaryChip[];
    skipped_count: number;
}

export interface SwipeNextResponse {
    session_id: string;
    session_status: 'running' | 'concluded' | 'archived';
    round: SwipeRoundInfo;
    confidence: SwipeConfidenceInfo;
    can_finish: boolean;
    can_undo: boolean;
    hide_source: boolean;
    empty_library: boolean;
    exhausted_library: boolean;
    card: SwipeCard | null;
    prefetch: SwipeCard[];
    round_summary: SwipeSummary | null;
}

export interface RecordSwipePayload {
    design_id: string;
    verdict: SwipeVerdict;
    chips: SwipeWhyChipKey[];
    comment?: string | null;
    dwell_ms: number | null;
    expanded: boolean;
    viewed_mobile: boolean;
}

export interface RecordSwipeResponse {
    swipe_id: string;
    design_id: string;
    idempotent_replay: boolean;
    session_status: 'running' | 'concluded' | 'archived';
    round: SwipeRoundInfo;
    confidence: SwipeConfidenceInfo;
    can_finish: boolean;
    can_undo: boolean;
    round_just_completed: boolean;
    converged_now: boolean;
    reached_cap_now: boolean;
}

export interface UndoSwipeResponse {
    undone_swipe_id: string;
    restored_design_id: string | null;
    session_status: 'running' | 'concluded' | 'archived';
    round: SwipeRoundInfo;
    confidence: SwipeConfidenceInfo;
    can_finish: boolean;
    can_undo: boolean;
}

export interface FinishSessionResponse {
    session_id: string;
    session_status: 'concluded';
    concluded_at: string | null;
    total_swipes: number;
    confidence: SwipeConfidenceInfo;
    profile_url: string;
}

export interface SwipePageProps {
    project: {
        id: string;
        name: string;
        client_name: string | null;
        status: string;
    };
    session: {
        id: string;
        status: 'running' | 'concluded' | 'archived';
        round: number;
        seed: number | null;
    } | null;
    initialState: SwipeNextResponse | null;
    whyChips: SwipeWhyChipOption[];
    profileUrl: string;
    evaluationUrl: string;
}
