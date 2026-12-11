import { Head, Link, router } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Badge,
    Button,
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@imajiner/admin-sdk/ui';
import { useState } from 'react';
import { EvaluationPanel } from '@/components/EvaluationPanel.tsx';
import { MarkdownPreview } from '@/components/MarkdownPreview.tsx';
import { ProjectShell } from '@/components/ProjectShell.tsx';
import { formatDateTime, ProjectStatusBadge } from '@/components/StatusBadge.tsx';
import type { ProjectShowProps, ProjectTab } from '@/types/projects.ts';

export default function ProjectsShow({
    project,
    sessions,
    earlierProjects,
    history,
    activeTab: initialTab,
    canManage,
    canRunCreate,
}: ProjectShowProps) {
    const [tab, setTab] = useState<ProjectTab>(initialTab);

    const handleSelectTab = (nextTab: ProjectTab) => {
        setTab(nextTab);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', nextTab);
        window.history.replaceState({}, '', url.toString());
    };

    return (
        <>
            <Head title={project.name} />

            <ProjectShell
                project={project}
                activeTab={tab}
                canManage={canManage}
                onSelectTab={handleSelectTab}
            >
                {tab === 'brief' && (
                    <div className="taste:grid taste:grid-cols-1 taste:gap-6 taste:lg:grid-cols-3">
                        <Card className="taste:lg:col-span-2">
                            <CardHeader className="taste:flex taste:flex-row taste:items-center taste:justify-between taste:gap-3">
                                <div>
                                    <CardTitle>Project brief</CardTitle>
                                    <CardDescription>
                                        Design goals, audience, required pages, and constraints.
                                    </CardDescription>
                                </div>
                                {canManage && (
                                    <Button variant="outline" size="sm" asChild>
                                        <Link href={adminUrl(`taste/projects/${project.id}/edit`)}>Edit</Link>
                                    </Button>
                                )}
                            </CardHeader>
                            <CardContent>
                                <MarkdownPreview content={project.brief} />
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>Details</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <dl className="taste:flex taste:flex-col taste:gap-3 taste:text-sm">
                                    <div>
                                        <dt className="taste:text-xs taste:text-muted-foreground">Status</dt>
                                        <dd className="taste:mt-1">
                                            <ProjectStatusBadge status={project.status} />
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="taste:text-xs taste:text-muted-foreground">Client</dt>
                                        <dd className="taste:text-foreground">{project.client_name ?? '—'}</dd>
                                    </div>
                                    <div>
                                        <dt className="taste:text-xs taste:text-muted-foreground">Industry</dt>
                                        <dd className="taste:text-foreground">{project.industry_label ?? '—'}</dd>
                                    </div>
                                    <div>
                                        <dt className="taste:text-xs taste:text-muted-foreground">Owner</dt>
                                        <dd className="taste:text-foreground">{project.owner?.name ?? '—'}</dd>
                                    </div>
                                    <div>
                                        <dt className="taste:text-xs taste:text-muted-foreground">Created</dt>
                                        <dd className="taste:text-xs taste:text-muted-foreground">
                                            {formatDateTime(project.created_at)}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="taste:text-xs taste:text-muted-foreground">Last updated</dt>
                                        <dd className="taste:text-xs taste:text-muted-foreground">
                                            {formatDateTime(project.updated_at)}
                                        </dd>
                                    </div>
                                </dl>

                                {canManage && project.status === 'designing' && (
                                    <div className="taste:mt-5 taste:border-t taste:border-border taste:pt-4">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                router.post(
                                                    adminUrl(`taste/projects/${project.id}/status`),
                                                    { status: 'done' },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Mark project done
                                        </Button>
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                )}

                {tab === 'evaluation' && (
                    <EvaluationPanel
                        project={project}
                        sessions={sessions}
                        earlierProjects={earlierProjects}
                        canManage={canManage}
                    />
                )}

                {tab === 'profile' && (
                    <Card>
                        <CardHeader>
                            <CardTitle>Taste profile</CardTitle>
                            <CardDescription>
                                Review board, manual attribute overrides, moodboard pins, and profile versions (W11).
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="taste:flex taste:flex-col taste:gap-4">
                            {project.confirmed_profile ? (
                                <p className="taste:text-sm taste:text-foreground">
                                    Confirmed profile v{project.confirmed_profile.version} (confirmed{' '}
                                    {formatDateTime(project.confirmed_profile.confirmed_at)}).
                                </p>
                            ) : (
                                <p className="taste:text-sm taste:text-muted-foreground">
                                    No confirmed taste profile yet. Conclude an evaluation session to generate and
                                    review a profile.
                                </p>
                            )}
                            <div>
                                <Button variant="outline" asChild>
                                    <Link href={adminUrl(`taste/projects/${project.id}/profile`)}>
                                        Open profile review board
                                    </Link>
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {tab === 'create' && (
                    <Card>
                        <CardHeader>
                            <CardTitle>Create</CardTitle>
                            <CardDescription>
                                Synthesized design brief, tokens, HTML directions, clone checks, and exports (W12).
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="taste:flex taste:flex-col taste:gap-4">
                            <p className="taste:text-sm taste:text-muted-foreground">
                                {project.confirmed_profile
                                    ? 'Ready to inspect or start Create runs from the confirmed profile.'
                                    : 'Confirm a taste profile before generating directions in Create.'}
                            </p>
                            <div>
                                <Button variant="outline" asChild>
                                    <Link href={adminUrl(`taste/projects/${project.id}/create`)}>
                                        {canRunCreate ? 'Open Create workspace' : 'View Create runs'}
                                    </Link>
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {tab === 'history' && (
                    <Card>
                        <CardHeader>
                            <CardTitle>Activity history</CardTitle>
                            <CardDescription>
                                Recorded project edits, status transitions, and evaluation session lifecycle events.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            {history.length === 0 ? (
                                <p className="taste:text-sm taste:text-muted-foreground">No recorded activity yet.</p>
                            ) : (
                                <ol className="taste:flex taste:flex-col taste:divide-y taste:divide-border">
                                    {history.map((entry) => (
                                        <li
                                            key={entry.id}
                                            className="taste:flex taste:flex-col taste:gap-1 taste:py-3 taste:first:pt-0 taste:last:pb-0 taste:sm:flex-row taste:sm:items-baseline taste:sm:justify-between"
                                        >
                                            <div className="taste:flex taste:flex-col taste:gap-1">
                                                <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                                    <span className="taste:text-sm taste:font-medium taste:text-foreground">
                                                        {entry.sentence}
                                                    </span>
                                                    <Badge variant="outline">{entry.source}</Badge>
                                                </div>
                                                {entry.note && (
                                                    <p className="taste:text-xs taste:text-muted-foreground">
                                                        {entry.note}
                                                    </p>
                                                )}
                                                {entry.changed.length > 0 && (
                                                    <p className="taste:text-xs taste:text-muted-foreground">
                                                        Fields changed: {entry.changed.join(', ')}
                                                    </p>
                                                )}
                                            </div>
                                            <span className="taste:shrink-0 taste:text-xs taste:text-muted-foreground">
                                                {formatDateTime(entry.created_at)}
                                            </span>
                                        </li>
                                    ))}
                                </ol>
                            )}
                        </CardContent>
                    </Card>
                )}
            </ProjectShell>
        </>
    );
}
