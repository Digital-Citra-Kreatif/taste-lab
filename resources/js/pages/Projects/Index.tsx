import { Head, Link, router } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Button,
    Card,
    PageHeader,
    SearchInput,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
    TrashBanner,
    TrashHint,
    TrashTitle,
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { Archive, RotateCcw } from 'lucide-react';
import { formatDateTime, ProjectStatusBadge } from '@/components/StatusBadge.tsx';
import type { ProjectItem, ProjectStatus } from '@/types/projects.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

interface PaginatedProjects {
    data: ProjectItem[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
}

interface Filters {
    scope: 'all' | 'mine';
    status: string;
    search: string;
    trashed: boolean;
}

interface Props {
    projects: PaginatedProjects;
    filters: Filters;
    trashedCount: number;
    statuses: ProjectStatus[];
    canManage: boolean;
}

const STATUS_LABELS: Record<string, string> = {
    all: 'All statuses',
    draft: 'Draft',
    evaluating: 'Evaluating',
    profiled: 'Profiled',
    designing: 'Designing',
    done: 'Done',
};

export default function ProjectsIndex({ projects, filters, trashedCount, statuses, canManage }: Props) {
    useBreadcrumbs([{ label: 'Projects' }]);

    const visit = (changes: Partial<Filters>) => {
        const next: Filters = { ...filters, ...changes };
        const params: Record<string, string> = {};

        if (next.scope === 'mine') {
            params.scope = 'mine';
        }
        if (next.status !== 'all') {
            params.status = next.status;
        }
        if (next.search.trim() !== '') {
            params.search = next.search.trim();
        }
        if (next.trashed) {
            params.trashed = '1';
        }

        router.get(adminUrl('taste/projects'), params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const handleRestore = (projectId: string) => {
        router.post(
            adminUrl(`taste/projects/${projectId}/restore`),
            {},
            { preserveScroll: true },
        );
    };

    const hasFilters = filters.scope === 'mine' || filters.status !== 'all' || filters.search !== '';

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <Head title="Projects" />

            <PageHeader
                title={filters.trashed ? <TrashTitle>Projects</TrashTitle> : 'Projects'}
                description="Client jobs, redesigns, and taste evaluations."
                primary={
                    canManage && !filters.trashed ? (
                        <Button asChild>
                            <Link href={adminUrl('taste/projects/create')}>New project</Link>
                        </Button>
                    ) : undefined
                }
            />

            {filters.trashed && (
                <TrashBanner
                    items="projects"
                    backLabel="Back to active projects"
                    onBack={() => visit({ trashed: false })}
                />
            )}

            <div className="taste:flex taste:flex-col taste:gap-2 taste:sm:flex-row taste:sm:flex-wrap taste:sm:items-center taste:sm:justify-between">
                <div className="taste:flex taste:flex-col taste:gap-2 taste:sm:flex-row taste:sm:flex-wrap taste:sm:items-center">
                    <div
                        className="taste:inline-flex taste:w-fit taste:rounded-lg taste:border taste:border-border taste:bg-muted/40 taste:p-0.5"
                        role="group"
                        aria-label="Project ownership filter"
                    >
                        <button
                            type="button"
                            onClick={() => visit({ scope: 'all' })}
                            className={`taste:rounded-md taste:px-3 taste:py-1 taste:text-xs taste:font-medium taste:transition-colors ${
                                filters.scope === 'all'
                                    ? 'taste:bg-background taste:text-foreground taste:shadow-xs'
                                    : 'taste:text-muted-foreground hover:taste:text-foreground'
                            }`}
                        >
                            All
                        </button>
                        <button
                            type="button"
                            onClick={() => visit({ scope: 'mine' })}
                            className={`taste:rounded-md taste:px-3 taste:py-1 taste:text-xs taste:font-medium taste:transition-colors ${
                                filters.scope === 'mine'
                                    ? 'taste:bg-background taste:text-foreground taste:shadow-xs'
                                    : 'taste:text-muted-foreground hover:taste:text-foreground'
                            }`}
                        >
                            Mine
                        </button>
                    </div>

                    <Select value={filters.status} onValueChange={(status: string) => visit({ status })}>
                        <SelectTrigger aria-label="Filter by status" className="taste:w-full taste:sm:w-40">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">All statuses</SelectItem>
                            {statuses.map((status) => (
                                <SelectItem key={status} value={status}>
                                    {STATUS_LABELS[status] ?? status}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <SearchInput
                        value={filters.search}
                        onSearch={(search) => visit({ search })}
                        placeholder="Search projects or clients…"
                        aria-label="Search projects"
                        className="taste:w-full taste:sm:w-64"
                    />
                </div>

                {!filters.trashed && trashedCount > 0 && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => visit({ trashed: true })}
                        className="taste:self-start taste:sm:self-auto"
                    >
                        <Archive className="taste:size-4" />
                        Archived ({trashedCount})
                    </Button>
                )}
            </div>

            <Card>
                {projects.data.length === 0 ? (
                    <div className="taste:flex taste:flex-col taste:items-center taste:justify-center taste:gap-3 taste:px-6 taste:py-12 taste:text-center">
                        <p className="taste:text-sm taste:text-muted-foreground">
                            {filters.trashed
                                ? 'No archived projects match your filters.'
                                : hasFilters
                                  ? 'No projects match your current filters.'
                                  : 'No projects yet.'}
                        </p>
                        {!filters.trashed && trashedCount > 0 && (
                            <TrashHint count={trashedCount} onShow={() => visit({ trashed: true })} />
                        )}
                        {!filters.trashed && canManage && !hasFilters && (
                            <Button asChild>
                                <Link href={adminUrl('taste/projects/create')}>Create your first project</Link>
                            </Button>
                        )}
                    </div>
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Project</TableHead>
                                <TableHead className="taste:hidden taste:sm:table-cell">Client</TableHead>
                                <TableHead className="taste:hidden taste:lg:table-cell">Industry</TableHead>
                                <TableHead className="taste:hidden taste:sm:table-cell">Status</TableHead>
                                <TableHead className="taste:hidden taste:md:table-cell">Updated</TableHead>
                                <TableHead className="taste:text-right">Actions</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {projects.data.map((project, index) => (
                                <TableRow
                                    key={project.id}
                                    className="sunrice-row-in"
                                    style={{ '--i': index } as React.CSSProperties}
                                >
                                    <TableCell className="taste:max-w-[220px] taste:whitespace-normal">
                                        {filters.trashed ? (
                                            <span className="taste:font-medium taste:text-foreground">
                                                {project.name}
                                            </span>
                                        ) : (
                                            <Link
                                                href={adminUrl(`taste/projects/${project.id}`)}
                                                className="taste:font-medium taste:text-foreground hover:taste:underline"
                                            >
                                                {project.name}
                                            </Link>
                                        )}
                                        <div className="taste:mt-1 taste:flex taste:flex-wrap taste:items-center taste:gap-1.5 taste:sm:hidden">
                                            <ProjectStatusBadge status={project.status} />
                                            {project.client_name && (
                                                <span className="taste:text-xs taste:text-muted-foreground">
                                                    {project.client_name}
                                                </span>
                                            )}
                                        </div>
                                        {project.owner && (
                                            <div className="taste:mt-0.5 taste:text-xs taste:text-muted-foreground">
                                                {project.owner.name}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell className="taste:hidden taste:sm:table-cell">
                                        {project.client_name ?? '—'}
                                    </TableCell>
                                    <TableCell className="taste:hidden taste:lg:table-cell">
                                        {project.industry_label ?? '—'}
                                    </TableCell>
                                    <TableCell className="taste:hidden taste:sm:table-cell">
                                        <ProjectStatusBadge status={project.status} />
                                    </TableCell>
                                    <TableCell className="taste:hidden taste:text-xs taste:text-muted-foreground taste:md:table-cell">
                                        {formatDateTime(project.updated_at)}
                                    </TableCell>
                                    <TableCell className="taste:text-right">
                                        {filters.trashed ? (
                                            canManage && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => handleRestore(project.id)}
                                                >
                                                    <RotateCcw className="taste:size-3.5" />
                                                    Restore
                                                </Button>
                                            )
                                        ) : (
                                            <div className="taste:inline-flex taste:items-center taste:gap-2">
                                                <Button variant="ghost" size="sm" asChild>
                                                    <Link href={adminUrl(`taste/projects/${project.id}`)}>Open</Link>
                                                </Button>
                                            </div>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </Card>

            {projects.last_page > 1 && (
                <div className="taste:flex taste:items-center taste:justify-between taste:text-xs taste:text-muted-foreground">
                    <span>
                        Page {projects.current_page} of {projects.last_page} ({projects.total} total)
                    </span>
                    <div className="taste:flex taste:items-center taste:gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={!projects.prev_page_url}
                            onClick={() => projects.prev_page_url && router.visit(projects.prev_page_url)}
                        >
                            Previous
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={!projects.next_page_url}
                            onClick={() => projects.next_page_url && router.visit(projects.next_page_url)}
                        >
                            Next
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}
