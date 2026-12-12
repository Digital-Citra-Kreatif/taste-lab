import { Link, router } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Button,
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    PageHeader,
    type PageHeaderMenuItem,
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { Archive, CheckCircle2, Pencil } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { ProjectStatusBadge } from '@/components/StatusBadge.tsx';
import type { ProjectItem, ProjectTab } from '@/types/projects.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

interface ProjectShellProps {
    project: ProjectItem;
    activeTab: ProjectTab;
    canManage: boolean;
    onSelectTab?: (tab: ProjectTab) => void;
    children: ReactNode;
}

export function ProjectShell({ project, activeTab, canManage, onSelectTab, children }: ProjectShellProps) {
    const [archiveOpen, setArchiveOpen] = useState(false);
    const [archiving, setArchiving] = useState(false);

    useBreadcrumbs([
        { label: 'Projects', href: adminUrl('taste/projects') },
        { label: project.name },
    ]);

    const metaParts = [
        project.client_name,
        project.industry_label,
        project.owner ? `Owner: ${project.owner.name}` : null,
    ].filter((part): part is string => Boolean(part));

    const menuItems: PageHeaderMenuItem[] = [];

    if (canManage) {
        menuItems.push({
            label: 'Edit project',
            href: adminUrl(`taste/projects/${project.id}/edit`),
            icon: <Pencil className="taste:size-4" />,
        });

        if (project.status === 'designing') {
            menuItems.push({
                label: 'Mark as done',
                icon: <CheckCircle2 className="taste:size-4" />,
                onSelect: () => {
                    router.post(
                        adminUrl(`taste/projects/${project.id}/status`),
                        { status: 'done' },
                        { preserveScroll: true },
                    );
                },
            });
        }

        menuItems.push({
            label: 'Archive project',
            icon: <Archive className="taste:size-4" />,
            destructive: true,
            onSelect: () => setArchiveOpen(true),
        });
    }

    const primaryAction =
        canManage && project.active_session?.status === 'running' ? (
            <Button asChild>
                <Link href={adminUrl(`taste/projects/${project.id}/swipe`)}>Open swipe mode</Link>
            </Button>
        ) : undefined;

    const tabs: Array<{ key: ProjectTab; label: string; href: string }> = [
        { key: 'brief', label: 'Brief', href: adminUrl(`taste/projects/${project.id}?tab=brief`) },
        {
            key: 'evaluation',
            label: 'Evaluation',
            href: canManage
                ? adminUrl(`taste/projects/${project.id}/evaluation`)
                : adminUrl(`taste/projects/${project.id}?tab=evaluation`),
        },
        { key: 'profile', label: 'Profile', href: adminUrl(`taste/projects/${project.id}/profile`) },
        { key: 'create', label: 'Create', href: adminUrl(`taste/projects/${project.id}?tab=create`) },
        { key: 'history', label: 'History', href: adminUrl(`taste/projects/${project.id}?tab=history`) },
    ];

    const handleArchive = () => {
        setArchiving(true);
        router.delete(adminUrl(`taste/projects/${project.id}`), {
            onFinish: () => {
                setArchiving(false);
                setArchiveOpen(false);
            },
        });
    };

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <PageHeader
                title={project.name}
                description={metaParts.length > 0 ? metaParts.join(' · ') : 'Taste Lab project'}
                back={{ href: adminUrl('taste/projects'), label: 'Projects' }}
                primary={primaryAction}
                menu={menuItems.length > 0 ? menuItems : undefined}
            >
                <ProjectStatusBadge status={project.status} />
            </PageHeader>

            <nav
                aria-label="Project sections"
                className="taste:flex taste:items-center taste:gap-1 taste:overflow-x-auto taste:border-b taste:border-border taste:pb-2"
            >
                {tabs.map((tab) => {
                    const isActive = tab.key === activeTab;
                    const className = isActive
                        ? 'taste:shrink-0 taste:rounded-md taste:bg-primary taste:px-3 taste:py-1.5 taste:text-sm taste:font-medium taste:text-primary-foreground'
                        : 'taste:shrink-0 taste:rounded-md taste:px-3 taste:py-1.5 taste:text-sm taste:text-muted-foreground hover:taste:bg-muted hover:taste:text-foreground';

                    if (onSelectTab && tab.key !== 'profile' && !(canManage && tab.key === 'evaluation')) {
                        return (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => onSelectTab(tab.key)}
                                aria-current={isActive ? 'page' : undefined}
                                className={className}
                            >
                                {tab.label}
                            </button>
                        );
                    }

                    return (
                        <Link
                            key={tab.key}
                            href={tab.href}
                            aria-current={isActive ? 'page' : undefined}
                            className={className}
                        >
                            {tab.label}
                        </Link>
                    );
                })}
            </nav>

            {children}

            <Dialog open={archiveOpen} onOpenChange={setArchiveOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Archive project?</DialogTitle>
                        <DialogDescription>
                            “{project.name}” will be moved to archived projects. Its sessions, swipes, and profiles stay
                            intact and can be restored at any time.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setArchiveOpen(false)}>
                            Cancel
                        </Button>
                        <Button type="button" variant="destructive" disabled={archiving} onClick={handleArchive}>
                            {archiving ? 'Archiving…' : 'Archive project'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
