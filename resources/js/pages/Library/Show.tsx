import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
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
    Tabs,
    TabsContent,
    TabsList,
    TabsTrigger,
    Textarea,
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { ExternalLink, Maximize2, Pencil, RefreshCw, RotateCcw } from 'lucide-react';
import { ScreenshotFlyout } from '@/components/library/ScreenshotFlyout.tsx';
import { AttributeSourceBadge, DesignStatusBadge } from '@/components/library/StatusBadge.tsx';
import {
    formatPercent,
    formatShortDate,
    STEP_LABELS,
    type EffectiveDesignAttribute,
    type LibrarySourceSummary,
    type QualityMetrics,
    type SelectOption,
} from '@/lib/libraryTypes.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

interface DesignDetailData {
    id: string;
    url: string;
    site_name: string;
    status: string;
    source: LibrarySourceSummary | null;
    source_kind: string | null;
    duplicate_of: { id: string; site_name: string; url: string } | null;
    headline_summary: string | null;
    description: string | null;
    quality: QualityMetrics | null;
    industry: string | null;
    notes: string | null;
    created_at: string | null;
    updated_at: string | null;
    screenshots: {
        fold: string | null;
        full: string | null;
        mobile: string | null;
        thumb: string | null;
        full_truncated: boolean;
        captured_at: string | null;
        bg_color: string;
    };
    branding: {
        colorScheme?: string;
        colors?: Record<string, string>;
        fonts?: Array<{ family: string; role?: string }>;
    } | null;
}

interface SimilarDesignItem {
    id: string;
    site_name: string;
    url: string;
    status: string;
    similarity: number;
    similarity_kind?: string;
    thumb_url: string | null;
    bg_color: string;
}

interface SwipeStats {
    total_swipes: number;
    project_count: number;
    verdict_counts: Record<string, number>;
    avg_dwell_ms: number | null;
    top_chips: Array<{ chip: string; count: number }>;
    recent_swipes: Array<{
        id: string;
        project_id: string | null;
        project_name: string;
        verdict: string;
        chips: string[];
        comment: string | null;
        dwell_ms: number | null;
        created_at: string | null;
    }>;
}

interface CaptureHistoryItem {
    id: string;
    is_current: boolean;
    captured_at: string | null;
    full_truncated: boolean;
    fold_url: string | null;
    full_url: string | null;
    mobile_url: string | null;
    thumb_url: string | null;
    firecrawl_meta: Record<string, unknown> | null;
}

interface ShowProps {
    design: DesignDetailData;
    taxonomyVersion: number;
    attributes: EffectiveDesignAttribute[];
    similarDesigns: SimilarDesignItem[];
    swipeStats: SwipeStats;
    captureHistory: CaptureHistoryItem[];
    qualityThresholds: {
        is_finished_site: number;
        obstructed_max: number;
        is_high_quality: number;
    };
    statuses: SelectOption[];
    curationSteps: string[];
    canManage: boolean;
}

export default function LibraryShow({
    design,
    taxonomyVersion,
    attributes,
    similarDesigns,
    swipeStats,
    captureHistory,
    qualityThresholds,
    statuses,
    curationSteps,
    canManage,
}: ShowProps) {
    useBreadcrumbs([
        { label: 'Library', href: adminUrl('taste/library') },
        { label: design.site_name },
    ]);

    const [viewportTab, setViewportTab] = useState<'fold' | 'mobile'>('fold');
    const [flyoutState, setFlyoutState] = useState<{
        open: boolean;
        imageUrl: string | null;
        truncated: boolean;
        variantLabel: string;
    }>({
        open: false,
        imageUrl: design.screenshots.full,
        truncated: design.screenshots.full_truncated,
        variantLabel: 'Full page (1440w)',
    });

    // Status & notes editor
    const [statusValue, setStatusValue] = useState<string>(design.status);
    const [duplicateOfId, setDuplicateOfId] = useState<string>(design.duplicate_of?.id ?? '');
    const [duplicateSearch, setDuplicateSearch] = useState<string>('');
    const [duplicateResults, setDuplicateResults] = useState<Array<{ id: string; site_name: string; url: string }>>(
        [],
    );
    const [notesValue, setNotesValue] = useState<string>(design.notes ?? '');
    const [savingStatus, setSavingStatus] = useState<boolean>(false);

    // Override dialog state
    const [editingAttr, setEditingAttr] = useState<EffectiveDesignAttribute | null>(null);
    const [overrideInput, setOverrideInput] = useState<string>('');
    const [savingOverride, setSavingOverride] = useState<boolean>(false);

    const groupedAttributes = useMemo(() => {
        const groups = new Map<string, EffectiveDesignAttribute[]>();
        for (const attr of attributes) {
            const list = groups.get(attr.group) ?? [];
            list.push(attr);
            groups.set(attr.group, list);
        }
        return Array.from(groups.entries());
    }, [attributes]);

    const openOverrideModal = (attr: EffectiveDesignAttribute) => {
        setEditingAttr(attr);
        if (attr.manual?.value !== null && attr.manual?.value !== undefined) {
            setOverrideInput(attr.manual.value);
        } else if (attr.effective_value !== null) {
            setOverrideInput(attr.effective_value);
        } else if (attr.kind === 'choice') {
            setOverrideInput(Object.keys(attr.options ?? {})[0] ?? '');
        } else if (attr.kind === 'score') {
            setOverrideInput('3');
        } else if (attr.kind === 'tag') {
            setOverrideInput('1.00');
        } else {
            setOverrideInput('');
        }
    };

    const submitOverride = () => {
        if (!editingAttr) return;
        setSavingOverride(true);
        router.put(
            adminUrl(`taste/library/designs/${design.id}/overrides`),
            {
                attribute_key: editingAttr.key,
                value: overrideInput,
            },
            {
                preserveScroll: true,
                onSuccess: () => setEditingAttr(null),
                onFinish: () => setSavingOverride(false),
            },
        );
    };

    const clearOverride = (attributeKey: string) => {
        router.delete(adminUrl(`taste/library/designs/${design.id}/overrides/${attributeKey}`), {
            preserveScroll: true,
        });
    };

    const submitStatusUpdate = () => {
        setSavingStatus(true);
        router.put(
            adminUrl(`taste/library/designs/${design.id}/status`),
            {
                status: statusValue,
                duplicate_of_id: statusValue === 'duplicate' ? duplicateOfId : null,
                notes: notesValue,
            },
            {
                preserveScroll: true,
                onFinish: () => setSavingStatus(false),
            },
        );
    };

    const runPipelineStep = (step: string) => {
        router.post(
            adminUrl(`taste/library/designs/${design.id}/rerun`),
            { step },
            { preserveScroll: true },
        );
    };

    const searchDuplicates = async (q: string) => {
        setDuplicateSearch(q);
        if (q.trim().length < 2) {
            setDuplicateResults([]);
            return;
        }
        const res = await fetch(
            `${adminUrl('taste/library/designs-search')}?q=${encodeURIComponent(q)}&exclude=${encodeURIComponent(design.id)}`,
            { headers: { Accept: 'application/json' } },
        );
        if (res.ok) {
            const payload = (await res.json()) as { data?: Array<{ id: string; site_name: string; url: string }> };
            setDuplicateResults(payload.data ?? []);
        }
    };

    const renderDistributionBars = (attr: EffectiveDesignAttribute) => {
        const dist = attr.effective_distribution;
        if (!dist) {
            return null;
        }

        if (attr.kind === 'choice') {
            const entries = Object.entries(dist)
                .sort((a, b) => b[1] - a[1])
                .slice(0, 5);

            return (
                <div className="taste:mt-2 taste:flex taste:flex-col taste:gap-1">
                    {entries.map(([optKey, prob]) => {
                        const pct = Math.round(prob * 100);
                        const label = attr.options?.[optKey] ?? optKey;
                        return (
                            <div key={optKey} className="taste:flex taste:items-center taste:gap-2 taste:text-xs">
                                <span className="taste:w-32 taste:truncate taste:text-muted-foreground">{label}</span>
                                <div className="taste:h-1.5 taste:flex-1 taste:overflow-hidden taste:rounded-full taste:bg-muted">
                                    <div
                                        className="taste:h-full taste:rounded-full taste:bg-primary/80"
                                        style={{ width: `${Math.max(0, Math.min(100, pct))}%` }}
                                    />
                                </div>
                                <span className="taste:w-9 taste:text-right taste:tabular-nums taste:text-muted-foreground">
                                    {pct}%
                                </span>
                            </div>
                        );
                    })}
                </div>
            );
        }

        if (attr.kind === 'score') {
            const min = attr.scale?.min ?? 1;
            const max = attr.scale?.max ?? 5;
            const levels: string[] = [];
            for (let i = min; i <= max; i++) {
                levels.push(String(i));
            }
            return (
                <div className="taste:mt-2 taste:flex taste:items-center taste:gap-1.5">
                    {levels.map((lvl) => {
                        const prob = dist[lvl] ?? 0;
                        const pct = Math.round(prob * 100);
                        return (
                            <div key={lvl} className="taste:flex taste:flex-1 taste:flex-col taste:items-center taste:gap-1">
                                <div className="taste:flex taste:h-8 taste:w-full taste:items-end taste:overflow-hidden taste:rounded-xs taste:bg-muted">
                                    <div
                                        className="taste:w-full taste:bg-primary/75"
                                        style={{ height: `${Math.max(4, pct)}%` }}
                                    />
                                </div>
                                <span className="taste:text-[10px] taste:tabular-nums taste:text-muted-foreground">
                                    {lvl} ({pct}%)
                                </span>
                            </div>
                        );
                    })}
                </div>
            );
        }

        if (attr.kind === 'tag') {
            const probYes = dist.yes ?? (attr.effective_value ? Number(attr.effective_value) : 0);
            const pct = Math.round(probYes * 100);
            return (
                <div className="taste:mt-1.5 taste:flex taste:items-center taste:gap-2 taste:text-xs">
                    <div className="taste:h-1.5 taste:flex-1 taste:overflow-hidden taste:rounded-full taste:bg-muted">
                        <div
                            className="taste:h-full taste:rounded-full taste:bg-primary/80"
                            style={{ width: `${Math.max(0, Math.min(100, pct))}%` }}
                        />
                    </div>
                    <span className="taste:w-10 taste:text-right taste:tabular-nums taste:text-muted-foreground">
                        {pct}%
                    </span>
                </div>
            );
        }

        return null;
    };

    const formatEffectiveValue = (attr: EffectiveDesignAttribute): string => {
        if (attr.effective_value === null) {
            return '—';
        }
        if (attr.kind === 'choice') {
            return attr.options?.[attr.effective_value] ?? attr.effective_value;
        }
        if (attr.kind === 'tag') {
            const p = Number(attr.effective_value);
            return Number.isFinite(p) ? `${Math.round(p * 100)}% yes` : attr.effective_value;
        }
        if (attr.kind === 'measured' && attr.key === 'm_motion_libs') {
            const mask = Number(attr.effective_value);
            const flags = attr.scale?.flags ?? {};
            const active = Object.entries(flags)
                .filter(([, bit]) => (mask & bit) !== 0)
                .map(([name]) => name);
            return active.length > 0 ? `${active.join(', ')} (${mask})` : 'none (0)';
        }
        if (attr.kind === 'measured' && attr.scale?.unit) {
            return `${attr.effective_value} ${attr.scale.unit}`;
        }
        if (attr.kind === 'score') {
            return `${attr.effective_value} / ${attr.scale?.max ?? 5}`;
        }
        return attr.effective_value;
    };

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <PageHeader
                title={design.site_name}
                back={{ href: adminUrl('taste/library'), label: 'Library' }}
                description={
                    <span className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                        <a
                            href={design.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="taste:inline-flex taste:items-center taste:gap-1 taste:text-foreground taste:hover:underline"
                        >
                            {design.url}
                            <ExternalLink className="taste:size-3.5" />
                        </a>
                        <span>·</span>
                        <span>
                            Source: <strong>{design.source?.name ?? design.source_kind ?? '—'}</strong>
                        </span>
                        {design.screenshots.captured_at ? (
                            <>
                                <span>·</span>
                                <span>Captured {formatShortDate(design.screenshots.captured_at)}</span>
                            </>
                        ) : null}
                    </span>
                }
                actions={
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() =>
                            setFlyoutState({
                                open: true,
                                imageUrl: design.screenshots.full,
                                truncated: design.screenshots.full_truncated,
                                variantLabel: 'Full page (1440w)',
                            })
                        }
                    >
                        <Maximize2 className="taste:size-4" />
                        Full-page screenshot
                    </Button>
                }
            >
                <DesignStatusBadge status={design.status} />
            </PageHeader>

            {design.duplicate_of ? (
                <div className="taste:rounded-lg taste:border taste:border-border taste:bg-muted/40 taste:px-4 taste:py-3 taste:text-sm">
                    Marked as duplicate of{' '}
                    <Link
                        href={adminUrl(`taste/library/designs/${design.duplicate_of.id}`)}
                        className="taste:font-medium taste:text-foreground taste:underline"
                    >
                        {design.duplicate_of.site_name}
                    </Link>{' '}
                    ({design.duplicate_of.url}).
                </div>
            ) : null}

            {/* Top layout: Screenshots + Description & Admin Controls */}
            <div className="taste:grid taste:grid-cols-1 taste:gap-6 taste:lg:grid-cols-12">
                <div className="taste:flex taste:flex-col taste:gap-4 taste:lg:col-span-7">
                    <Card>
                        <CardHeader className="taste:flex taste:flex-row taste:flex-wrap taste:items-center taste:justify-between taste:gap-2">
                            <div>
                                <CardTitle>Captures</CardTitle>
                                <CardDescription>
                                    Toggle fold (1440×900) and mobile (390×844), or open the scrollable full capture.
                                </CardDescription>
                            </div>
                            <Tabs
                                value={viewportTab}
                                onValueChange={(v: string) => setViewportTab(v === 'mobile' ? 'mobile' : 'fold')}
                            >
                                <TabsList>
                                    <TabsTrigger value="fold">Fold (1440×900)</TabsTrigger>
                                    <TabsTrigger value="mobile">Mobile (390×844)</TabsTrigger>
                                </TabsList>
                            </Tabs>
                        </CardHeader>
                        <CardContent>
                            <Tabs value={viewportTab}>
                                <TabsContent value="fold" className="taste:mt-0">
                                    <div
                                        className="taste:overflow-hidden taste:rounded-lg taste:border taste:border-border"
                                        style={{ backgroundColor: design.screenshots.bg_color }}
                                    >
                                        {design.screenshots.fold ? (
                                            <img
                                                src={design.screenshots.fold}
                                                alt={`${design.site_name} fold screenshot`}
                                                className="taste:h-auto taste:w-full taste:object-contain"
                                            />
                                        ) : (
                                            <div className="taste:flex taste:h-64 taste:items-center taste:justify-center taste:text-sm taste:text-muted-foreground">
                                                No fold capture yet.
                                            </div>
                                        )}
                                    </div>
                                </TabsContent>
                                <TabsContent value="mobile" className="taste:mt-0">
                                    <div className="taste:flex taste:justify-center taste:rounded-lg taste:border taste:border-border taste:bg-muted/30 taste:p-4">
                                        {design.screenshots.mobile ? (
                                            <img
                                                src={design.screenshots.mobile}
                                                alt={`${design.site_name} mobile screenshot`}
                                                className="taste:max-h-[540px] taste:w-auto taste:max-w-[390px] taste:rounded-md taste:border taste:border-border taste:object-contain taste:shadow-xs"
                                            />
                                        ) : (
                                            <div className="taste:flex taste:h-64 taste:items-center taste:justify-center taste:text-sm taste:text-muted-foreground">
                                                No mobile capture yet.
                                            </div>
                                        )}
                                    </div>
                                </TabsContent>
                            </Tabs>
                        </CardContent>
                    </Card>

                    {/* Description & Branding */}
                    <Card>
                        <CardHeader>
                            <CardTitle>Description & quality</CardTitle>
                        </CardHeader>
                        <CardContent className="taste:flex taste:flex-col taste:gap-4">
                            {design.headline_summary ? (
                                <p className="taste:text-sm taste:font-medium taste:text-foreground">
                                    {design.headline_summary}
                                </p>
                            ) : null}
                            <p className="taste:text-sm taste:leading-relaxed taste:text-muted-foreground">
                                {design.description ?? 'No AI description generated yet.'}
                            </p>

                            <div className="taste:grid taste:grid-cols-1 taste:gap-3 taste:border-t taste:border-border taste:pt-3 taste:sm:grid-cols-3">
                                <div className="taste:rounded-md taste:border taste:border-border taste:px-3 taste:py-2">
                                    <div className="taste:text-xs taste:text-muted-foreground">
                                        Finished site (≥ {formatPercent(qualityThresholds.is_finished_site)})
                                    </div>
                                    <div className="taste:mt-0.5 taste:text-sm taste:font-semibold taste:tabular-nums">
                                        {formatPercent(design.quality?.is_finished_site)}
                                    </div>
                                </div>
                                <div className="taste:rounded-md taste:border taste:border-border taste:px-3 taste:py-2">
                                    <div className="taste:text-xs taste:text-muted-foreground">
                                        Obstructed (≤ {formatPercent(qualityThresholds.obstructed_max)})
                                    </div>
                                    <div className="taste:mt-0.5 taste:text-sm taste:font-semibold taste:tabular-nums">
                                        {formatPercent(design.quality?.obstructed)}
                                    </div>
                                </div>
                                <div className="taste:rounded-md taste:border taste:border-border taste:px-3 taste:py-2">
                                    <div className="taste:text-xs taste:text-muted-foreground">
                                        High quality (≥ {formatPercent(qualityThresholds.is_high_quality)})
                                    </div>
                                    <div className="taste:mt-0.5 taste:text-sm taste:font-semibold taste:tabular-nums">
                                        {formatPercent(design.quality?.is_high_quality)}
                                    </div>
                                </div>
                            </div>

                            {design.branding && (design.branding.colors || design.branding.fonts) ? (
                                <div className="taste:flex taste:flex-col taste:gap-2 taste:border-t taste:border-border taste:pt-3">
                                    <div className="taste:flex taste:items-center taste:gap-2 taste:text-xs taste:font-medium taste:text-muted-foreground">
                                        <span>Capture branding</span>
                                        <Badge variant="secondary">measured</Badge>
                                    </div>
                                    <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-3">
                                        {Object.entries(design.branding.colors ?? {}).map(([role, hex]) => (
                                            <div key={role} className="taste:flex taste:items-center taste:gap-1.5 taste:text-xs">
                                                <span
                                                    className="taste:inline-block taste:size-4 taste:rounded-xs taste:border taste:border-border"
                                                    style={{ backgroundColor: hex }}
                                                />
                                                <span className="taste:text-muted-foreground">{role}:</span>
                                                <code className="taste:font-mono">{hex}</code>
                                            </div>
                                        ))}
                                    </div>
                                    {design.branding.fonts && design.branding.fonts.length > 0 ? (
                                        <div className="taste:flex taste:flex-wrap taste:gap-2 taste:text-xs text-muted-foreground">
                                            {design.branding.fonts.map((f, i) => (
                                                <Badge key={`${f.family}-${i}`} variant="outline">
                                                    {f.family}
                                                    {f.role ? ` (${f.role})` : ''}
                                                </Badge>
                                            ))}
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}
                        </CardContent>
                    </Card>
                </div>

                {/* Right column: Admin Actions, Similar Designs, Swipe Stats, Capture History */}
                <div className="taste:flex taste:flex-col taste:gap-4 taste:lg:col-span-5">
                    {canManage ? (
                        <Card>
                            <CardHeader>
                                <CardTitle>Curation & status</CardTitle>
                                <CardDescription>
                                    Override status manually or re-run individual pipeline steps.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="taste:flex taste:flex-col taste:gap-4">
                                <div className="taste:flex taste:flex-col taste:gap-2">
                                    <Label className="taste:text-xs">Status</Label>
                                    <Select value={statusValue} onValueChange={setStatusValue}>
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {statuses.map((s) => (
                                                <SelectItem key={s.value} value={s.value}>
                                                    {s.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>

                                {statusValue === 'duplicate' ? (
                                    <div className="taste:flex taste:flex-col taste:gap-2">
                                        <Label className="taste:text-xs">Duplicate of (search by site or URL)</Label>
                                        <Input
                                            value={duplicateSearch}
                                            onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                                void searchDuplicates(e.target.value)
                                            }
                                            placeholder="Type at least 2 characters..."
                                        />
                                        {duplicateOfId ? (
                                            <div className="taste:text-xs taste:text-muted-foreground">
                                                Selected original ID: <code>{duplicateOfId}</code>
                                            </div>
                                        ) : null}
                                        {duplicateResults.length > 0 ? (
                                            <div className="taste:max-h-36 taste:overflow-y-auto taste:rounded-md taste:border taste:border-border">
                                                {duplicateResults.map((cand) => (
                                                    <button
                                                        key={cand.id}
                                                        type="button"
                                                        onClick={() => {
                                                            setDuplicateOfId(cand.id);
                                                            setDuplicateSearch(cand.site_name);
                                                            setDuplicateResults([]);
                                                        }}
                                                        className="taste:flex taste:w-full taste:items-center taste:justify-between taste:px-3 taste:py-1.5 taste:text-left taste:text-xs taste:hover:bg-accent"
                                                    >
                                                        <span className="taste:truncate taste:font-medium">
                                                            {cand.site_name}
                                                        </span>
                                                        <span className="taste:truncate taste:text-muted-foreground">
                                                            {cand.url}
                                                        </span>
                                                    </button>
                                                ))}
                                            </div>
                                        ) : null}
                                    </div>
                                ) : null}

                                <div className="taste:flex taste:flex-col taste:gap-2">
                                    <Label className="taste:text-xs">Admin notes</Label>
                                    <Textarea
                                        rows={2}
                                        value={notesValue}
                                        onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
                                            setNotesValue(e.target.value)
                                        }
                                        placeholder="Optional curation notes..."
                                    />
                                </div>

                                <Button type="button" size="sm" disabled={savingStatus} onClick={submitStatusUpdate}>
                                    Save status & notes
                                </Button>

                                <div className="taste:border-t taste:border-border taste:pt-3">
                                    <div className="taste:mb-2 taste:text-xs taste:font-medium taste:text-muted-foreground">
                                        Re-run pipeline steps
                                    </div>
                                    <div className="taste:flex taste:flex-wrap taste:gap-1.5">
                                        {curationSteps.map((step) => (
                                            <Button
                                                key={step}
                                                type="button"
                                                size="xs"
                                                variant={step === 'all' ? 'secondary' : 'outline'}
                                                onClick={() => runPipelineStep(step)}
                                            >
                                                <RefreshCw className="taste:size-3" />
                                                {STEP_LABELS[step] ?? step}
                                            </Button>
                                        ))}
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    ) : null}

                    {/* Swipe Stats Across Projects */}
                    <Card>
                        <CardHeader>
                            <CardTitle>Swipe stats across projects</CardTitle>
                            <CardDescription>
                                {swipeStats.total_swipes} swipe{swipeStats.total_swipes === 1 ? '' : 's'} across{' '}
                                {swipeStats.project_count} project{swipeStats.project_count === 1 ? '' : 's'}
                                {swipeStats.avg_dwell_ms !== null
                                    ? ` · Avg dwell ${(swipeStats.avg_dwell_ms / 1000).toFixed(1)}s`
                                    : ''}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="taste:flex taste:flex-col taste:gap-3">
                            <div className="taste:grid taste:grid-cols-4 taste:gap-2 taste:text-center">
                                {(
                                    [
                                        ['like', 'Like'],
                                        ['super_like', 'Super'],
                                        ['dislike', 'Dislike'],
                                        ['skip', 'Skip'],
                                    ] as const
                                ).map(([key, label]) => (
                                    <div
                                        key={key}
                                        className="taste:rounded-md taste:border taste:border-border taste:px-2 taste:py-1.5"
                                    >
                                        <div className="taste:text-base taste:font-semibold taste:tabular-nums">
                                            {swipeStats.verdict_counts[key] ?? 0}
                                        </div>
                                        <div className="taste:text-[11px] taste:text-muted-foreground">{label}</div>
                                    </div>
                                ))}
                            </div>

                            {swipeStats.top_chips.length > 0 ? (
                                <div className="taste:flex taste:flex-wrap taste:gap-1.5">
                                    {swipeStats.top_chips.map((c) => (
                                        <Badge key={c.chip} variant="outline">
                                            {c.chip} · {c.count}
                                        </Badge>
                                    ))}
                                </div>
                            ) : null}

                            {swipeStats.recent_swipes.length > 0 ? (
                                <div className="taste:flex taste:flex-col taste:divide-y taste:divide-border taste:rounded-md taste:border taste:border-border">
                                    {swipeStats.recent_swipes.slice(0, 6).map((sw) => (
                                        <div
                                            key={sw.id}
                                            className="taste:flex taste:items-start taste:justify-between taste:gap-2 taste:px-3 taste:py-2 taste:text-xs"
                                        >
                                            <div className="taste:min-w-0">
                                                <div className="taste:truncate taste:font-medium">
                                                    {sw.project_name}
                                                </div>
                                                {sw.comment ? (
                                                    <div className="taste:mt-0.5 taste:text-muted-foreground">
                                                        “{sw.comment}”
                                                    </div>
                                                ) : null}
                                            </div>
                                            <Badge variant="outline" className="taste:shrink-0">
                                                {sw.verdict.replace('_', ' ')}
                                            </Badge>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="taste:text-xs taste:text-muted-foreground">No swipes recorded yet.</p>
                            )}
                        </CardContent>
                    </Card>

                    {/* Capture History */}
                    <Card>
                        <CardHeader>
                            <CardTitle>Capture history</CardTitle>
                            <CardDescription>{captureHistory.length} capture(s) stored</CardDescription>
                        </CardHeader>
                        <CardContent>
                            {captureHistory.length === 0 ? (
                                <p className="taste:text-xs taste:text-muted-foreground">No captures recorded yet.</p>
                            ) : (
                                <div className="taste:flex taste:flex-col taste:divide-y taste:divide-border taste:rounded-md taste:border taste:border-border">
                                    {captureHistory.map((cap) => (
                                        <div
                                            key={cap.id}
                                            className="taste:flex taste:items-center taste:justify-between taste:gap-2 taste:px-3 taste:py-2 taste:text-xs"
                                        >
                                            <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-1.5">
                                                <span className="taste:font-medium">
                                                    {formatShortDate(cap.captured_at)}
                                                </span>
                                                {cap.is_current ? <Badge variant="success">current</Badge> : null}
                                                {cap.full_truncated ? (
                                                    <Badge variant="warning">truncated</Badge>
                                                ) : null}
                                            </div>
                                            {cap.full_url ? (
                                                <Button
                                                    type="button"
                                                    size="xs"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        setFlyoutState({
                                                            open: true,
                                                            imageUrl: cap.full_url,
                                                            truncated: cap.full_truncated,
                                                            variantLabel: `Capture ${formatShortDate(cap.captured_at)}`,
                                                        })
                                                    }
                                                >
                                                    View full
                                                </Button>
                                            ) : null}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>

            {/* Similar Designs */}
            <Card>
                <CardHeader>
                    <CardTitle>Similar designs</CardTitle>
                    <CardDescription>
                        {similarDesigns.some((s) => s.similarity_kind === 'tags')
                            ? 'Nearest neighbours by tag/measurement agreement (image embeddings deferred in Ember-only mode).'
                            : 'Nearest neighbours by cosine similarity on cached image embeddings.'}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {similarDesigns.length === 0 ? (
                        <p className="taste:text-sm taste:text-muted-foreground">
                            No similar designs found yet (embeddings deferred in Ember-only mode; tag-based
                            neighbours appear once designs are tagged).
                        </p>
                    ) : (
                        <div className="taste:grid taste:grid-cols-2 taste:gap-3 taste:sm:grid-cols-4">
                            {similarDesigns.map((sim) => (
                                <Link
                                    key={sim.id}
                                    href={adminUrl(`taste/library/designs/${sim.id}`)}
                                    className="taste:group taste:flex taste:flex-col taste:overflow-hidden taste:rounded-lg taste:border taste:border-border taste:bg-card taste:transition-shadow taste:hover:shadow-card"
                                >
                                    <div
                                        className="taste:aspect-[16/10] taste:w-full taste:overflow-hidden taste:border-b taste:border-border"
                                        style={{ backgroundColor: sim.bg_color }}
                                    >
                                        {sim.thumb_url ? (
                                            <img
                                                src={sim.thumb_url}
                                                alt={`${sim.site_name} thumbnail`}
                                                loading="lazy"
                                                className="taste:h-full taste:w-full taste:object-cover taste:object-top"
                                            />
                                        ) : null}
                                    </div>
                                    <div className="taste:flex taste:items-center taste:justify-between taste:gap-2 taste:px-2.5 taste:py-2 taste:text-xs">
                                        <span className="taste:truncate taste:font-medium taste:group-hover:underline">
                                            {sim.site_name}
                                        </span>
                                        <Badge variant="outline" className="taste:shrink-0 taste:tabular-nums">
                                            {(sim.similarity * 100).toFixed(1)}% {sim.similarity_kind === 'tags' ? 'tag match' : 'cosine'}
                                        </Badge>
                                    </div>
                                </Link>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>

            {/* Taxonomy Attributes & Manual Overrides */}
            <Card>
                <CardHeader>
                    <CardTitle>Taxonomy attributes & measurements (v{taxonomyVersion})</CardTitle>
                    <CardDescription>
                        Measured values come from HTML/CSS/pixels; AI tags show model probabilities; manual overrides
                        always win over AI.
                    </CardDescription>
                </CardHeader>
                <CardContent className="taste:flex taste:flex-col taste:gap-6">
                    {groupedAttributes.map(([groupName, groupAttrs]) => (
                        <div key={groupName} className="taste:flex taste:flex-col taste:gap-3">
                            <h3 className="taste:border-b taste:border-border taste:pb-1.5 taste:text-sm taste:font-semibold">
                                {groupName}
                            </h3>
                            <div className="taste:grid taste:grid-cols-1 taste:gap-3 taste:md:grid-cols-2">
                                {groupAttrs.map((attr) => (
                                    <div
                                        key={attr.key}
                                        className={`taste:flex taste:flex-col taste:justify-between taste:rounded-lg taste:border taste:p-3 ${
                                            attr.has_override
                                                ? 'taste:border-primary/40 taste:bg-accent-tint'
                                                : 'taste:border-border'
                                        }`}
                                    >
                                        <div>
                                            <div className="taste:flex taste:items-start taste:justify-between taste:gap-2">
                                                <div className="taste:min-w-0">
                                                    <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-1.5">
                                                        <span className="taste:text-sm taste:font-medium">
                                                            {attr.label}
                                                        </span>
                                                        <AttributeSourceBadge source={attr.effective_source} />
                                                        {attr.core ? <Badge variant="outline">core</Badge> : null}
                                                    </div>
                                                    <div className="taste:mt-0.5 taste:text-sm taste:font-semibold taste:text-foreground">
                                                        {formatEffectiveValue(attr)}
                                                    </div>
                                                </div>

                                                {canManage ? (
                                                    <div className="taste:flex taste:shrink-0 taste:items-center taste:gap-1">
                                                        <Button
                                                            type="button"
                                                            size="icon-xs"
                                                            variant="ghost"
                                                            title={`Override ${attr.label}`}
                                                            aria-label={`Override ${attr.label}`}
                                                            onClick={() => openOverrideModal(attr)}
                                                        >
                                                            <Pencil className="taste:size-3.5" />
                                                        </Button>
                                                        {attr.has_override ? (
                                                            <Button
                                                                type="button"
                                                                size="icon-xs"
                                                                variant="ghost"
                                                                title={`Clear manual override for ${attr.label}`}
                                                                aria-label={`Clear manual override for ${attr.label}`}
                                                                onClick={() => clearOverride(attr.key)}
                                                            >
                                                                <RotateCcw className="taste:size-3.5" />
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                ) : null}
                                            </div>

                                            {attr.has_override && attr.ai?.value ? (
                                                <div className="taste:mt-1 taste:text-xs taste:text-muted-foreground">
                                                    AI suggested:{' '}
                                                    <span className="taste:line-through">
                                                        {attr.kind === 'choice'
                                                            ? (attr.options?.[attr.ai.value] ?? attr.ai.value)
                                                            : attr.ai.value}
                                                    </span>
                                                </div>
                                            ) : null}

                                            {renderDistributionBars(attr)}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    ))}
                </CardContent>
            </Card>

            {/* Full-page Screenshot Flyout */}
            <ScreenshotFlyout
                open={flyoutState.open}
                onClose={() => setFlyoutState((prev) => ({ ...prev, open: false }))}
                title={design.site_name}
                subtitle={design.url}
                imageUrl={flyoutState.imageUrl}
                truncated={flyoutState.truncated}
                variantLabel={flyoutState.variantLabel}
            />

            {/* Manual Override Dialog (closes with Sunrice Dialog's plain X) */}
            <Dialog open={editingAttr !== null} onOpenChange={(open: boolean) => !open && setEditingAttr(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Manual override: {editingAttr?.label}</DialogTitle>
                        <DialogDescription>
                            Saved with source &ldquo;manual&rdquo;. Manual overrides win over AI predictions in library
                            filters, coverage, and preference models.
                        </DialogDescription>
                    </DialogHeader>

                    {editingAttr ? (
                        <div className="taste:flex taste:flex-col taste:gap-3">
                            {editingAttr.kind === 'choice' ? (
                                <div>
                                    <Label className="taste:mb-1 taste:block taste:text-xs">Option</Label>
                                    <Select value={overrideInput} onValueChange={setOverrideInput}>
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {Object.entries(editingAttr.options ?? {}).map(([k, label]) => (
                                                <SelectItem key={k} value={k}>
                                                    {label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            ) : editingAttr.kind === 'tag' ? (
                                <div>
                                    <Label className="taste:mb-1 taste:block taste:text-xs">
                                        Tag presence (1.00 = Yes, 0.00 = No, or 0..1 probability)
                                    </Label>
                                    <div className="taste:mb-2 taste:flex taste:gap-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant={overrideInput === '1.00' ? 'default' : 'outline'}
                                            onClick={() => setOverrideInput('1.00')}
                                        >
                                            Present (1.00)
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant={overrideInput === '0.00' ? 'default' : 'outline'}
                                            onClick={() => setOverrideInput('0.00')}
                                        >
                                            Absent (0.00)
                                        </Button>
                                    </div>
                                    <Input
                                        type="number"
                                        min="0"
                                        max="1"
                                        step="0.05"
                                        value={overrideInput}
                                        onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                            setOverrideInput(e.target.value)
                                        }
                                    />
                                </div>
                            ) : (
                                <div>
                                    <Label className="taste:mb-1 taste:block taste:text-xs">
                                        Value ({editingAttr.scale?.min ?? '—'} .. {editingAttr.scale?.max ?? '—'})
                                    </Label>
                                    <Input
                                        type="number"
                                        step="any"
                                        min={editingAttr.scale?.min}
                                        max={editingAttr.scale?.max}
                                        value={overrideInput}
                                        onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                            setOverrideInput(e.target.value)
                                        }
                                    />
                                </div>
                            )}
                        </div>
                    ) : null}

                    <DialogFooter>
                        <Button type="button" size="sm" disabled={savingOverride} onClick={submitOverride}>
                            Save override
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
