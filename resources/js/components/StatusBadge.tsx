import { Badge } from '@imajiner/admin-sdk/ui';
import type { ProjectStatus, SessionStatus } from '@/types/projects.ts';

const PROJECT_STATUS_META: Record<ProjectStatus, { label: string; variant: 'secondary' | 'warning' | 'default' | 'success' | 'outline' }> = {
    draft: { label: 'Draft', variant: 'secondary' },
    evaluating: { label: 'Evaluating', variant: 'warning' },
    profiled: { label: 'Profiled', variant: 'default' },
    designing: { label: 'Designing', variant: 'outline' },
    done: { label: 'Done', variant: 'success' },
};

const SESSION_STATUS_META: Record<SessionStatus, { label: string; variant: 'warning' | 'success' | 'secondary' }> = {
    running: { label: 'Running', variant: 'warning' },
    concluded: { label: 'Concluded', variant: 'success' },
    archived: { label: 'Archived', variant: 'secondary' },
};

export function ProjectStatusBadge({ status }: { status: ProjectStatus }) {
    const meta = PROJECT_STATUS_META[status];

    return <Badge variant={meta.variant}>{meta.label}</Badge>;
}

export function SessionStatusBadge({ status }: { status: SessionStatus }) {
    const meta = SESSION_STATUS_META[status];

    return <Badge variant={meta.variant}>{meta.label}</Badge>;
}

export function formatDateTime(iso: string | null): string {
    if (!iso) {
        return '—';
    }

    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return parsed.toLocaleString(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}
