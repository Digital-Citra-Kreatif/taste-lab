import { Link } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { Card, CardContent, PageHeader, useBreadcrumbs } from '@imajiner/admin-sdk/ui';
import type { ReactNode } from 'react';

export interface BreadcrumbItem {
    label: string;
    href?: string;
}

export interface PlaceholderPageProps {
    title: string;
    description: string;
    breadcrumbs?: BreadcrumbItem[];
    actions?: ReactNode;
    children?: ReactNode;
}

export function PlaceholderPage({
    title,
    description,
    breadcrumbs,
    actions,
    children,
}: PlaceholderPageProps) {
    useBreadcrumbs(breadcrumbs ?? [{ label: title }]);

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <PageHeader title={title} description={description} actions={actions} />
            <Card>
                <CardContent className="taste:py-6 taste:text-sm taste:text-muted-foreground">
                    {children ?? (
                        <p>
                            Placeholder page for <strong className="taste:text-foreground">{title}</strong>.
                        </p>
                    )}
                </CardContent>
            </Card>
        </div>
    );
}

export function ProjectTabs({ projectId, active }: { projectId: string; active: 'overview' | 'evaluation' | 'profile' | 'create' }) {
    const tabs: Array<{ key: typeof active; label: string; path: string }> = [
        { key: 'overview', label: 'Brief & Overview', path: `taste/projects/${projectId}` },
        { key: 'evaluation', label: 'Evaluation', path: `taste/projects/${projectId}/evaluation` },
        { key: 'profile', label: 'Profile', path: `taste/projects/${projectId}/profile` },
        { key: 'create', label: 'Create', path: `taste/projects/${projectId}/create` },
    ];

    return (
        <div className="taste:flex taste:flex-wrap taste:gap-2 taste:border-b taste:border-border taste:pb-3">
            {tabs.map((tab) => (
                <Link
                    key={tab.key}
                    href={adminUrl(tab.path)}
                    className={
                        tab.key === active
                            ? 'taste:rounded-md taste:bg-primary taste:px-3 taste:py-1.5 taste:text-sm taste:font-medium taste:text-primary-foreground'
                            : 'taste:rounded-md taste:px-3 taste:py-1.5 taste:text-sm taste:text-muted-foreground hover:taste:bg-muted'
                    }
                >
                    {tab.label}
                </Link>
            ))}
        </div>
    );
}
