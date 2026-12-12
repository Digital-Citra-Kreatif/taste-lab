import { useState } from 'react';
import { router } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Badge,
    Button,
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    Input,
    Label,
    PageHeader,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
    Switch,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
    Textarea,
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { Pencil, Play, Plus, Trash2 } from 'lucide-react';
import { CrawlStatusBadge } from '@/components/library/StatusBadge.tsx';
import { formatShortDate, type PaginationMeta, type SelectOption } from '@/lib/libraryTypes.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

interface SourceItem {
    id: string;
    name: string;
    kind: 'gallery' | 'own' | 'manual' | 'search';
    config: Record<string, unknown>;
    active: boolean;
    last_crawled_at: string | null;
    designs_count: number;
    published_designs_count: number;
    crawl_runs_count: number;
    created_at: string | null;
}

interface CrawlRunItem {
    id: string;
    source_id: string;
    source_name: string;
    source_kind: string | null;
    status: string;
    stats: Record<string, unknown>;
    started_at: string | null;
    finished_at: string | null;
    error: string | null;
    created_at: string | null;
}

interface SourcesPageProps {
    sources: SourceItem[];
    crawlRuns: PaginationMeta<CrawlRunItem>;
    filters: {
        source_id: string;
        run_status: string;
    };
    sourceKinds: SelectOption[];
    crawlStatuses: SelectOption[];
    industries: Record<string, string>;
}

export default function LibrarySources({
    sources,
    crawlRuns,
    filters,
    sourceKinds,
    crawlStatuses,
    industries,
}: SourcesPageProps) {
    useBreadcrumbs([
        { label: 'Library', href: adminUrl('taste/library') },
        { label: 'Sources & crawls' },
    ]);

    // Manual URL paste state
    const [manualUrls, setManualUrls] = useState<string>('');
    const [manualSourceId, setManualSourceId] = useState<string>('');
    const [manualIndustry, setManualIndustry] = useState<string>('');
    const [pasting, setPasting] = useState<boolean>(false);

    // Source CRUD dialog state
    const [dialogOpen, setDialogOpen] = useState<boolean>(false);
    const [editingSource, setEditingSource] = useState<SourceItem | null>(null);
    const [formName, setFormName] = useState<string>('');
    const [formKind, setFormKind] = useState<'gallery' | 'own' | 'manual' | 'search'>('gallery');
    const [formActive, setFormActive] = useState<boolean>(true);
    const [formUrl, setFormUrl] = useState<string>('');
    const [formQuery, setFormQuery] = useState<string>('');
    const [formMaxPages, setFormMaxPages] = useState<string>('5');
    const [formConfigJson, setFormConfigJson] = useState<string>('{}');
    const [savingSource, setSavingSource] = useState<boolean>(false);

    const openCreateDialog = () => {
        setEditingSource(null);
        setFormName('');
        setFormKind('gallery');
        setFormActive(true);
        setFormUrl('');
        setFormQuery('');
        setFormMaxPages('5');
        setFormConfigJson('{}');
        setDialogOpen(true);
    };

    const openEditDialog = (source: SourceItem) => {
        setEditingSource(source);
        setFormName(source.name);
        setFormKind(source.kind);
        setFormActive(source.active);
        setFormUrl(typeof source.config.url === 'string' ? source.config.url : '');
        setFormQuery(typeof source.config.query === 'string' ? source.config.query : '');
        setFormMaxPages(
            typeof source.config.max_pages === 'number' || typeof source.config.max_pages === 'string'
                ? String(source.config.max_pages)
                : '5',
        );
        setFormConfigJson(JSON.stringify(source.config ?? {}, null, 2));
        setDialogOpen(true);
    };

    const submitSource = () => {
        let parsedConfig: Record<string, unknown> = {};
        try {
            const raw = JSON.parse(formConfigJson || '{}');
            if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
                parsedConfig = raw as Record<string, unknown>;
            }
        } catch {
            parsedConfig = {};
        }

        if (formKind === 'gallery') {
            if (formUrl.trim()) parsedConfig.url = formUrl.trim();
            if (formMaxPages) parsedConfig.max_pages = Number(formMaxPages) || 5;
        } else if (formKind === 'search') {
            if (formQuery.trim()) parsedConfig.query = formQuery.trim();
        }

        setSavingSource(true);
        const payload = {
            name: formName,
            kind: formKind,
            active: formActive,
            config: parsedConfig,
        };

        if (editingSource) {
            router.put(adminUrl(`taste/library/sources/${editingSource.id}`), payload as never, {
                preserveScroll: true,
                onSuccess: () => setDialogOpen(false),
                onFinish: () => setSavingSource(false),
            });
        } else {
            router.post(adminUrl('taste/library/sources'), payload as never, {
                preserveScroll: true,
                onSuccess: () => setDialogOpen(false),
                onFinish: () => setSavingSource(false),
            });
        }
    };

    const deleteSource = (source: SourceItem) => {
        router.delete(adminUrl(`taste/library/sources/${source.id}`), {
            preserveScroll: true,
        });
    };

    const triggerCrawl = (source: SourceItem) => {
        router.post(adminUrl(`taste/library/sources/${source.id}/crawl`), {}, { preserveScroll: true });
    };

    const submitManualUrls = () => {
        if (!manualUrls.trim()) return;
        setPasting(true);
        router.post(
            adminUrl('taste/library/manual-urls'),
            {
                urls: manualUrls,
                source_id: manualSourceId || null,
                industry: manualIndustry || null,
            },
            {
                preserveScroll: true,
                onSuccess: () => setManualUrls(''),
                onFinish: () => setPasting(false),
            },
        );
    };

    const filterRuns = (patch: Partial<{ source_id: string; run_status: string }>) => {
        const next = { ...filters, ...patch };
        const params: Record<string, string> = {};
        if (next.source_id) params.source_id = next.source_id;
        if (next.run_status) params.run_status = next.run_status;
        router.get(adminUrl('taste/library/sources'), params, { preserveScroll: true, preserveState: true });
    };

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <PageHeader
                title="Sources & crawls"
                back={{ href: adminUrl('taste/library'), label: 'Library' }}
                description="Manage gallery, own, manual, and search sources, paste URLs directly, and inspect crawl run history."
                primary={
                    <Button type="button" size="sm" onClick={openCreateDialog}>
                        <Plus className="taste:size-4" />
                        New source
                    </Button>
                }
            />

            {/* Manual URL Paste */}
            <Card>
                <CardHeader>
                    <CardTitle>Paste URLs (single or bulk)</CardTitle>
                    <CardDescription>
                        One URL per line (or comma-separated). Normalized URLs are deduplicated and queued as{' '}
                        <code>pending</code> designs.
                    </CardDescription>
                </CardHeader>
                <CardContent className="taste:flex taste:flex-col taste:gap-3">
                    <Textarea
                        rows={4}
                        value={manualUrls}
                        onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => setManualUrls(e.target.value)}
                        placeholder={'https://studio.example.com\nhttps://editorial-site.example.org'}
                    />
                    <div className="taste:flex taste:flex-col taste:gap-2 taste:sm:flex-row taste:sm:items-end">
                        <div className="taste:flex-1">
                            <Label className="taste:mb-1 taste:block taste:text-xs">Source (optional)</Label>
                            <Select
                                value={manualSourceId || '__auto__'}
                                onValueChange={(v: string) => setManualSourceId(v === '__auto__' ? '' : v)}
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Default Manual URLs source" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="__auto__">Default (Manual URLs)</SelectItem>
                                    {sources.map((s) => (
                                        <SelectItem key={s.id} value={s.id}>
                                            {s.name} ({s.kind})
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="taste:flex-1">
                            <Label className="taste:mb-1 taste:block taste:text-xs">Industry hint (optional)</Label>
                            <Select
                                value={manualIndustry || '__none__'}
                                onValueChange={(v: string) => setManualIndustry(v === '__none__' ? '' : v)}
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Auto-detect during tagging" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="__none__">Auto-detect during tagging</SelectItem>
                                    {Object.entries(industries).map(([k, lbl]) => (
                                        <SelectItem key={k} value={k}>
                                            {lbl}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <Button type="button" size="sm" disabled={pasting || !manualUrls.trim()} onClick={submitManualUrls}>
                            Add pending designs
                        </Button>
                    </div>
                </CardContent>
            </Card>

            {/* Sources List */}
            <Card>
                <CardHeader>
                    <CardTitle>Sources ({sources.length})</CardTitle>
                </CardHeader>
                <CardContent className="taste:overflow-x-auto">
                    {sources.length === 0 ? (
                        <p className="taste:text-sm taste:text-muted-foreground">No sources configured yet.</p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Name</TableHead>
                                    <TableHead>Kind</TableHead>
                                    <TableHead>State</TableHead>
                                    <TableHead>Designs</TableHead>
                                    <TableHead>Last crawled</TableHead>
                                    <TableHead className="taste:text-right">Actions</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {sources.map((source) => (
                                    <TableRow key={source.id}>
                                        <TableCell>
                                            <div className="taste:font-medium">{source.name}</div>
                                            {typeof source.config.url === 'string' ? (
                                                <div className="taste:max-w-[260px] taste:truncate taste:text-xs taste:text-muted-foreground">
                                                    {source.config.url}
                                                </div>
                                            ) : typeof source.config.query === 'string' ? (
                                                <div className="taste:max-w-[260px] taste:truncate taste:text-xs taste:text-muted-foreground">
                                                    “{source.config.query}”
                                                </div>
                                            ) : null}
                                        </TableCell>
                                        <TableCell>
                                            <Badge variant="outline">{source.kind}</Badge>
                                        </TableCell>
                                        <TableCell>
                                            <Badge variant={source.active ? 'success' : 'secondary'}>
                                                {source.active ? 'active' : 'paused'}
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="taste:tabular-nums">
                                            {source.published_designs_count} / {source.designs_count}
                                        </TableCell>
                                        <TableCell className="taste:text-xs taste:text-muted-foreground">
                                            {formatShortDate(source.last_crawled_at)}
                                        </TableCell>
                                        <TableCell className="taste:text-right">
                                            <div className="taste:flex taste:justify-end taste:gap-1">
                                                <Button
                                                    type="button"
                                                    size="xs"
                                                    variant="outline"
                                                    onClick={() => triggerCrawl(source)}
                                                >
                                                    <Play className="taste:size-3" />
                                                    Crawl
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="icon-xs"
                                                    variant="ghost"
                                                    aria-label={`Edit ${source.name}`}
                                                    onClick={() => openEditDialog(source)}
                                                >
                                                    <Pencil className="taste:size-3.5" />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="icon-xs"
                                                    variant="ghost"
                                                    aria-label={`Delete ${source.name}`}
                                                    onClick={() => deleteSource(source)}
                                                >
                                                    <Trash2 className="taste:size-3.5" />
                                                </Button>
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>

            {/* Crawl Run History */}
            <Card>
                <CardHeader className="taste:flex taste:flex-col taste:justify-between taste:gap-3 taste:sm:flex-row taste:sm:items-center">
                    <div>
                        <CardTitle>Crawl run history</CardTitle>
                        <CardDescription>Recent source crawls and discovery stats.</CardDescription>
                    </div>
                    <div className="taste:flex taste:flex-wrap taste:gap-2">
                        <Select
                            value={filters.source_id || '__all__'}
                            onValueChange={(v: string) => filterRuns({ source_id: v === '__all__' ? '' : v })}
                        >
                            <SelectTrigger className="taste:w-[170px]">
                                <SelectValue placeholder="All sources" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="__all__">All sources</SelectItem>
                                {sources.map((s) => (
                                    <SelectItem key={s.id} value={s.id}>
                                        {s.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>

                        <Select
                            value={filters.run_status || '__all__'}
                            onValueChange={(v: string) => filterRuns({ run_status: v === '__all__' ? '' : v })}
                        >
                            <SelectTrigger className="taste:w-[145px]">
                                <SelectValue placeholder="All statuses" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="__all__">All statuses</SelectItem>
                                {crawlStatuses.map((s) => (
                                    <SelectItem key={s.value} value={s.value}>
                                        {s.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </CardHeader>
                <CardContent className="taste:overflow-x-auto">
                    {crawlRuns.data.length === 0 ? (
                        <p className="taste:text-sm taste:text-muted-foreground">No crawl runs recorded yet.</p>
                    ) : (
                        <>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Source</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead>Found / Queued / Skipped</TableHead>
                                        <TableHead>Started</TableHead>
                                        <TableHead>Error</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {crawlRuns.data.map((run) => (
                                        <TableRow key={run.id}>
                                            <TableCell className="taste:font-medium">{run.source_name}</TableCell>
                                            <TableCell>
                                                <CrawlStatusBadge status={run.status} />
                                            </TableCell>
                                            <TableCell className="taste:tabular-nums taste:text-xs">
                                                {String(run.stats.urls_found ?? 0)} / {String(run.stats.queued ?? 0)} /{' '}
                                                {String(run.stats.skipped_existing ?? 0)}
                                            </TableCell>
                                            <TableCell className="taste:text-xs taste:text-muted-foreground">
                                                {formatShortDate(run.started_at ?? run.created_at)}
                                            </TableCell>
                                            <TableCell className="taste:max-w-[240px] taste:truncate taste:text-xs taste:text-destructive">
                                                {run.error ?? '—'}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>

                            {crawlRuns.last_page > 1 ? (
                                <div className="taste:mt-4 taste:flex taste:items-center taste:justify-end taste:gap-2">
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        disabled={!crawlRuns.prev_page_url}
                                        onClick={() =>
                                            crawlRuns.prev_page_url && router.visit(crawlRuns.prev_page_url)
                                        }
                                    >
                                        Previous
                                    </Button>
                                    <span className="taste:text-xs taste:text-muted-foreground">
                                        Page {crawlRuns.current_page} / {crawlRuns.last_page}
                                    </span>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        disabled={!crawlRuns.next_page_url}
                                        onClick={() =>
                                            crawlRuns.next_page_url && router.visit(crawlRuns.next_page_url)
                                        }
                                    >
                                        Next
                                    </Button>
                                </div>
                            ) : null}
                        </>
                    )}
                </CardContent>
            </Card>

            {/* Create / Edit Source Dialog */}
            <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editingSource ? `Edit source: ${editingSource.name}` : 'New source'}</DialogTitle>
                        <DialogDescription>
                            Configure a gallery, own portfolio, manual batch, or search source.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="taste:flex taste:flex-col taste:gap-3">
                        <div>
                            <Label className="taste:mb-1 taste:block taste:text-xs">Name</Label>
                            <Input
                                value={formName}
                                onChange={(e: React.ChangeEvent<HTMLInputElement>) => setFormName(e.target.value)}
                                placeholder="e.g. Minimal Gallery"
                            />
                        </div>

                        <div>
                            <Label className="taste:mb-1 taste:block taste:text-xs">Kind</Label>
                            <Select
                                value={formKind}
                                onValueChange={(v: string) =>
                                    setFormKind(v as 'gallery' | 'own' | 'manual' | 'search')
                                }
                            >
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {sourceKinds.map((k) => (
                                        <SelectItem key={k.value} value={k.value}>
                                            {k.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        {formKind === 'gallery' ? (
                            <div className="taste:grid taste:grid-cols-1 taste:gap-3 taste:sm:grid-cols-3">
                                <div className="taste:sm:col-span-2">
                                    <Label className="taste:mb-1 taste:block taste:text-xs">Gallery URL</Label>
                                    <Input
                                        value={formUrl}
                                        onChange={(e: React.ChangeEvent<HTMLInputElement>) => setFormUrl(e.target.value)}
                                        placeholder="https://minimal.gallery"
                                    />
                                </div>
                                <div>
                                    <Label className="taste:mb-1 taste:block taste:text-xs">Max pages</Label>
                                    <Input
                                        type="number"
                                        min="1"
                                        value={formMaxPages}
                                        onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                            setFormMaxPages(e.target.value)
                                        }
                                    />
                                </div>
                            </div>
                        ) : null}

                        {formKind === 'search' ? (
                            <div>
                                <Label className="taste:mb-1 taste:block taste:text-xs">Search query</Label>
                                <Input
                                    value={formQuery}
                                    onChange={(e: React.ChangeEvent<HTMLInputElement>) => setFormQuery(e.target.value)}
                                    placeholder="award winning brutalist architecture website"
                                />
                            </div>
                        ) : null}

                        <div>
                            <Label className="taste:mb-1 taste:block taste:text-xs">Config JSON</Label>
                            <Textarea
                                rows={3}
                                className="taste:font-mono taste:text-xs"
                                value={formConfigJson}
                                onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
                                    setFormConfigJson(e.target.value)
                                }
                            />
                        </div>

                        <label className="taste:flex taste:items-center taste:justify-between taste:rounded-md taste:border taste:border-border taste:px-3 taste:py-2 taste:text-sm">
                            <span>Active</span>
                            <Switch checked={formActive} onCheckedChange={setFormActive} />
                        </label>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            size="sm"
                            disabled={savingSource || !formName.trim()}
                            onClick={submitSource}
                        >
                            {editingSource ? 'Save changes' : 'Create source'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
