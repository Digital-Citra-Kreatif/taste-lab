import type { ProjectItem } from '@/types/projects.ts';

export type ProfileStatus = 'draft' | 'confirmed' | 'superseded';

export type TraitDirection = 'like' | 'neutral' | 'dislike';

export interface ProfileVersionSummary {
    id: string;
    version: number;
    status: ProfileStatus;
    session_id: string;
    narrative_edited: boolean;
    overrides_count: number;
    pinned_count: number;
    excluded_count: number;
    confirmed_at: string | null;
    confirmed_by: { id: number; name: string } | null;
    created_at: string | null;
}

export interface TraitOption {
    value: string;
    label: string;
    feature: string;
    mean: number;
}

export interface EvidenceDesign {
    design_id: string;
    site_name: string;
    url: string;
    verdict: string;
    thumb_url: string | null;
    fold_url: string | null;
    full_url: string | null;
    blurhash: string | null;
    bg_color: string;
    chips: string[];
    comment: string | null;
    writer_cited: boolean;
}

export interface TraitChip {
    id: string;
    feature: string;
    attribute: string;
    attribute_label: string;
    group: string;
    kind: string;
    value: string;
    value_label: string;
    direction: TraitDirection;
    strength: number;
    weight: number;
    mean: number;
    variance: number;
    confidence: number;
    settled: boolean;
    overridden: boolean;
    override_direction: TraitDirection | null;
    why: string | null;
    claim_review?: 'wrong' | 'depends' | 'doesnt_matter' | string | null;
    supporting_design?: EvidenceDesign | null;
    contradicting_design?: EvidenceDesign | null;
    evidence_designs: EvidenceDesign[];
    options: TraitOption[];
}

export type ClaimReviewKind = 'wrong' | 'depends' | 'doesnt_matter';

export interface CommentInterpretationGroup {
    group: string;
    choice: string | null;
    applied_direction: string | null;
    probabilities: Record<string, number>;
    corrected?: boolean;
}

export interface CommentInterpretation {
    swipe_id: string;
    design_id: string | null;
    design_label: string | null;
    comment: string;
    actionable: boolean;
    groups: CommentInterpretationGroup[];
}

export interface UnclearItem {
    attribute: string;
    attribute_label: string;
    group: string;
    kind: string;
    core: boolean;
    confidence: number;
    note: string;
    feature: string;
    options: TraitOption[];
}

export interface MoodboardCard {
    design_id: string;
    site_name: string;
    host: string;
    url: string;
    verdict: string;
    predicted_p: number | null;
    headline_summary: string | null;
    description: string | null;
    thumb_url: string | null;
    fold_url: string | null;
    full_url: string | null;
    blurhash: string | null;
    bg_color: string;
    chips: string[];
    comment: string | null;
    pinned: boolean;
    excluded: boolean;
}

export interface WriterDirection {
    name: string;
    share: number;
}

export interface TokensDirection {
    type?: string;
    palette?: string;
    spacing?: string;
    radius?: string;
    imagery?: string;
}

export interface ProfileDiffTraitChange {
    key: string;
    attribute: string;
    attribute_label: string;
    value: string | null;
    kind: 'added' | 'removed' | 'moved' | 'strength_changed';
    before_column: string | null;
    after_column: string | null;
    before_strength: number | null;
    after_strength: number | null;
}

export interface ProfileDiffDesignRef {
    id: string;
    label: string;
}

export interface ProfileDiffLine {
    type: 'same' | 'added' | 'removed';
    text: string;
}

export interface ProfileDiff {
    baseline_id: string;
    baseline_version: number;
    candidate_id: string;
    candidate_version: number;
    has_changes: boolean;
    traits: ProfileDiffTraitChange[];
    moodboard: {
        pinned_added: ProfileDiffDesignRef[];
        pinned_removed: ProfileDiffDesignRef[];
        excluded_added: ProfileDiffDesignRef[];
        excluded_removed: ProfileDiffDesignRef[];
    };
    narrative: {
        changed: boolean;
        baseline: string;
        candidate: string;
        lines: ProfileDiffLine[];
    };
    notes: {
        changed: boolean;
        baseline: string | null;
        candidate: string | null;
    };
    weight_deltas: Array<{
        feature: string;
        before: number;
        after: number;
        delta: number;
    }>;
}

export interface ProfileBoardData {
    id: string;
    version: number;
    status: ProfileStatus;
    session_id: string;
    session_status: string;
    can_refine: boolean;
    narrative_md: string;
    narrative_edited: boolean;
    notes: string;
    confirmed_at: string | null;
    confirmed_by: { id: number; name: string } | null;
    created_at: string | null;
    writer_output: {
        summary: string;
        directions: WriterDirection[];
        tensions: string[];
        tokens_direction: TokensDirection | null;
        do: string[];
        dont: string[];
    };
    columns: {
        like: TraitChip[];
        neutral: TraitChip[];
        dislike: TraitChip[];
    };
    unclear: UnclearItem[];
    evidence_revision?: number | null;
    session_evidence_revision?: number;
    draft_stale?: boolean;
    comment_interpretations?: CommentInterpretation[];
    moodboard: {
        liked: MoodboardCard[];
        excluded: MoodboardCard[];
        pinned_count: number;
        excluded_count: number;
    };
    overrides_count: number;
}

export interface ProfileBoardProps {
    project: ProjectItem;
    canManage: boolean;
    canRunCreate: boolean;
    versions: ProfileVersionSummary[];
    confirmedProfileVersion: number | null;
    swipeUrl: string;
    activeSessionStatus: string | null;
    diffAgainstConfirmed: ProfileDiff | null;
    diffAgainstPrevious?: ProfileDiff | null;
    profile: ProfileBoardData | null;
}
