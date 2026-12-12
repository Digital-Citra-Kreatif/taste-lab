export type ProjectStatus = 'draft' | 'evaluating' | 'profiled' | 'designing' | 'done';

export type SessionStatus = 'running' | 'concluded' | 'archived';

export type SessionStartMode = 'blank' | 'from_project' | 'continue';

export interface SessionSummary {
    id: string;
    status: SessionStatus;
    start_mode: SessionStartMode;
    start_from_profile_id: string | null;
    start_from_project: { id: string; name: string } | null;
    taxonomy_version: number;
    seed: number | null;
    round: number;
    swipes_count: number;
    non_skip_swipes?: number;
    min_swipes?: number;
    can_conclude?: boolean;
    stop_reason?: string | null;
    convergence: {
        confidence?: number;
        settled_share?: number;
        rolling_accuracy?: number;
        estimated_remaining?: number;
        converged?: boolean;
    } | null;
    concluded_at: string | null;
    archived_at: string | null;
    archived_reason: string | null;
    archived_by: { id: number; name: string } | null;
    created_at: string | null;
}

export interface ProjectItem {
    id: string;
    name: string;
    client_name: string | null;
    brief: string | null;
    industry: string | null;
    industry_label: string | null;
    status: ProjectStatus;
    active_session_id: string | null;
    confirmed_profile_id: string | null;
    owner: { id: number; name: string } | null;
    active_session: SessionSummary | null;
    confirmed_profile: {
        id: string;
        version: number;
        confirmed_at: string | null;
    } | null;
    created_at: string | null;
    updated_at: string | null;
    deleted_at: string | null;
}

export interface EarlierProjectOption {
    id: string;
    name: string;
    client_name: string | null;
    industry: string | null;
    industry_label: string | null;
    confirmed_profile_id: string;
    confirmed_at: string | null;
    summary: string | null;
}

export interface HistoryItem {
    id: number;
    source: string;
    user_name: string | null;
    action: string;
    sentence: string;
    note: string | null;
    changed: string[];
    created_at: string | null;
}

export type ProjectTab = 'brief' | 'evaluation' | 'profile' | 'create' | 'history';

export interface ProjectShowProps {
    project: ProjectItem;
    sessions: SessionSummary[];
    earlierProjects: EarlierProjectOption[];
    history: HistoryItem[];
    industries: Record<string, string>;
    activeTab: ProjectTab;
    canManage: boolean;
    canRunCreate: boolean;
}
