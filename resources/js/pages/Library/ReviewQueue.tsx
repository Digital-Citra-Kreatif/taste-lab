import { useCallback, useEffect, useMemo, useState } from 'react';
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
    Tabs,
    TabsContent,
    TabsList,
    TabsTrigger,
    Textarea,
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { Check, Copy, ExternalLink, Maximize2, X } from 'lucide-react';
import { ScreenshotFlyout } from '@/components/library/ScreenshotFlyout.tsx';
import { DesignStatusBadge } from '@/components/library/StatusBadge.tsx';
import {
    formatPercent,
    formatShortDate,
    type DesignCardItem,
    type EffectiveDesignAttribute,
} from '@/lib/libraryTypes.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

interface SimilarCandidate {
    id: string;
    site_name: string;
    url: string;
    status: string;
    similarity: number;
    similarity_kind?: string;
    thumb_url: string | null;
}

interface ActiveReviewDesign extends DesignCardItem {
    description: string | null;
    notes: string | null;
    full_truncated: boolean;
    attributes: EffectiveDesignAttribute[];
    similar_designs: SimilarCandidate[];
}

interface ReviewQueueProps {
    totalCount: number;
    queue: DesignCardItem[];
    activeDesign: ActiveReviewDesign | null;
    qualityThresholds: {
        is_finished_site: number;
        obstructed_max: number;
        is_high_quality: number;
    };
}

export default function LibraryReviewQueue({
    totalCount,
    queue,
    activeDesign,
    qualityThresholds,
}: ReviewQueueProps) {
    useBreadcrumbs([
        { label: 'Library', href: adminUrl('taste/library') },
        { label: 'Review queue' },
    ]);

    const [viewportTab, setViewportTab] = useState<'fold' | 'mobile'>('fold');
    const [flyoutOpen, setFlyoutOpen] = useState<boolean>(false);
    const [notes, setNotes] = useState<string>(activeDesign?.notes ?? '');
    const [submitting, setSubmitting] = useState<boolean>(false);

    const [duplicateDialogOpen, setDuplicateDialogOpen] = useState<boolean>(false);
    const [duplicateOfId, setDuplicateOfId] = useState<string>('');
    const [duplicateQuery, setDuplicateQuery] = useState<string>('');
    const [searchResults, setSearchResults] = useState<SimilarCandidate[]>([]);

    useEffect(() => {
        setNotes(activeDesign?.notes ?? '');
        setDuplicateOfId(activeDesign?.similar_designs[0]?.id ?? '');
        setDuplicateDialogOpen(false);
        setFlyoutOpen(false);
    }, [activeDesign?.id]);

    const currentIndex = useMemo(() => {
        if (!activeDesign) return -1;
        return queue.findIndex((item) => item.id === activeDesign.id);
    }, [queue, activeDesign]);

    const visitDesign = useCallback((designId: string) => {
        router.get(
            adminUrl('taste/library/review-queue'),
            { design: designId },
            { preserveScroll: true },
        );
    }, []);

    const submitDecision = useCallback(
        (action: 'approve' | 'reject' | 'duplicate', dupId?: string) => {
            if (!activeDesign || submitting) return;
            setSubmitting(true);
            router.post(
                adminUrl(`taste/library/review-queue/${activeDesign.id}/decide`),
                {
                    action,
                    duplicate_of_id: action === 'duplicate' ? (dupId ?? duplicateOfId) : null,
                    notes: notes || null,
                },
                {
                    preserveScroll: true,
                    onSuccess: () => setDuplicateDialogOpen(false),
                    onFinish: () => setSubmitting(false),
                },
            );
        },
        [activeDesign, duplicateOfId, notes, submitting],
    );

    useEffect(() => {
        if (!activeDesign) return;

        const onKeyDown = (event: KeyboardEvent) => {
            const target = event.target as HTMLElement | null;
            const tag = target?.tagName ?? '';
            if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target?.isContentEditable) {
                return;
            }
            if (duplicateDialogOpen || event.metaKey || event.ctrlKey || event.altKey) {
                return;
            }

            if (event.code === 'Space') {
                event.preventDefault();
                setFlyoutOpen((v) => !v);
                return;
            }

            if (flyoutOpen) {
                return;
            }

            const key = event.key.toLowerCase();
            if (key === 'a' || event.key === 'ArrowRight') {
                event.preventDefault();
                submitDecision('approve');
            } else if (key === 'r' || event.key === 'ArrowLeft') {
                event.preventDefault();
                submitDecision('reject');
            } else if (key === 'd') {
                event.preventDefault();
                setDuplicateDialogOpen(true);
            } else if ((key === 'j' || event.key === 'ArrowDown') && currentIndex >= 0 && currentIndex + 1 < queue.length) {
                event.preventDefault();
                const next = queue[currentIndex + 1];
                if (next) visitDesign(next.id);
            } else if ((key === 'k' || event.key === 'ArrowUp') && currentIndex > 0) {
                event.preventDefault();
                const prev = queue[currentIndex - 1];
                if (prev) visitDesign(prev.id);
            }
        };

        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [activeDesign, currentIndex, duplicateDialogOpen, flyoutOpen, queue, submitDecision, visitDesign]);

    const runDuplicateSearch = async (q: string) => {
        setDuplicateQuery(q);
        if (!activeDesign || q.trim().length < 2) {
            setSearchResults([]);
            return;
        }
        const res = await fetch(
            `${adminUrl('taste/library/designs-search')}?q=${encodeURIComponent(q)}&exclude=${encodeURIComponent(activeDesign.id)}`,
            { headers: { Accept: 'application/json' } },
        );
        if (res.ok) {
            const payload = (await res.json()) as { data?: SimilarCandidate[] };
            setSearchResults(payload.data ?? []);
        }
    };

    return (
        <div className="taste:flex taste:flex-col taste:gap-5">
            <DemoModeBadge />
            <PageHeader
                title="Review queue"
                back={{ href: adminUrl('taste/library'), label: 'Library' }}
                description={`${totalCount} design${totalCount === 1 ? '' : 's'} awaiting quality gate review · Keys: A approve, R reject, D duplicate, Space full page, J/K next/prev`}
            />

            {!activeDesign ? (
                <Card>
                    <CardContent className="taste:py-12 taste:text-center taste:text-sm taste:text-muted-foreground">
                        Queue is clear — no designs are currently in <strong>review</strong> status.
                    </CardContent>
                </Card>
            ) : (
                <div className="taste:grid taste:grid-cols-1 taste:gap-6 taste:lg:grid-cols-12">
                    {/* Queue Strip */}
                    <Card className="taste:lg:col-span-3">
                        <CardHeader className="taste:pb-3">
                            <CardTitle className="taste:text-sm">Queue ({totalCount})</CardTitle>
                            <CardDescription>Select a design or step with J / K</CardDescription>
                        </CardHeader>
                        <CardContent className="taste:flex taste:max-h-[260px] taste:flex-col taste:gap-1.5 taste:overflow-y-auto taste:lg:max-h-[680px]">
                            {queue.map((item, idx) => {
                                const isActive = item.id === activeDesign.id;
                                return (
                                    <button
                                        key={item.id}
                                        type="button"
                                        onClick={() => visitDesign(item.id)}
                                        className={`taste:flex taste:items-center taste:gap-2.5 taste:rounded-md taste:border taste:p-2 taste:text-left taste:transition-colors ${
                                            isActive
                                                ? 'taste:border-primary taste:bg-accent-tint'
                                                : 'taste:border-transparent taste:hover:bg-muted/50'
                                        }`}
                                    >
                                        <span className="taste:w-5 taste:shrink-0 taste:text-xs taste:tabular-nums taste:text-muted-foreground">
                                            {idx + 1}
                                        </span>
                                        <div className="taste:min-w-0 taste:flex-1">
                                            <div className="taste:truncate taste:text-xs taste:font-medium">
                                                {item.site_name}
                                            </div>
                                            <div className="taste:truncate taste:text-[11px] taste:text-muted-foreground">
                                                {item.host} · Q {formatPercent(item.quality?.is_high_quality)}
                                            </div>
                                        </div>
                                    </button>
                                );
                            })}
                        </CardContent>
                    </Card>

                    {/* Active Review Workspace */}
                    <div className="taste:flex taste:flex-col taste:gap-4 taste:lg:col-span-9">
                        {/* Decision Bar */}
                        <Card>
                            <CardContent className="taste:flex taste:flex-col taste:gap-4 taste:pt-5">
                                <div className="taste:flex taste:flex-col taste:justify-between taste:gap-3 taste:sm:flex-row taste:sm:items-center">
                                    <div className="taste:min-w-0">
                                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                            <Link
                                                href={adminUrl(`taste/library/designs/${activeDesign.id}`)}
                                                className="taste:truncate taste:text-base taste:font-semibold taste:hover:underline"
                                            >
                                                {activeDesign.site_name}
                                            </Link>
                                            <DesignStatusBadge status={activeDesign.status} />
                                        </div>
                                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2 taste:text-xs taste:text-muted-foreground">
                                            <a
                                                href={activeDesign.url}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="taste:inline-flex taste:items-center taste:gap-1 taste:hover:underline"
                                            >
                                                {activeDesign.url}
                                                <ExternalLink className="taste:size-3" />
                                            </a>
                                            <span>·</span>
                                            <span>{activeDesign.source?.name ?? activeDesign.source_kind ?? '—'}</span>
                                            <span>·</span>
                                            <span>{formatShortDate(activeDesign.captured_at)}</span>
                                        </div>
                                    </div>

                                    <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="default"
                                            disabled={submitting}
                                            onClick={() => submitDecision('approve')}
                                        >
                                            <Check className="taste:size-4" />
                                            Approve (A)
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="destructive"
                                            disabled={submitting}
                                            onClick={() => submitDecision('reject')}
                                        >
                                            <X className="taste:size-4" />
                                            Reject (R)
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={submitting}
                                            onClick={() => setDuplicateDialogOpen(true)}
                                        >
                                            <Copy className="taste:size-4" />
                                            Duplicate (D)
                                        </Button>
                                    </div>
                                </div>

                                {/* Quality Gate Breakdown */}
                                <div className="taste:grid taste:grid-cols-1 taste:gap-2 taste:sm:grid-cols-3">
                                    {(
                                        [
                                            {
                                                label: 'Finished site',
                                                val: activeDesign.quality?.is_finished_site,
                                                pass:
                                                    (activeDesign.quality?.is_finished_site ?? 0) >=
                                                    qualityThresholds.is_finished_site,
                                                rule: `≥ ${formatPercent(qualityThresholds.is_finished_site)}`,
                                            },
                                            {
                                                label: 'Obstructed',
                                                val: activeDesign.quality?.obstructed,
                                                pass:
                                                    (activeDesign.quality?.obstructed ?? 1) <=
                                                    qualityThresholds.obstructed_max,
                                                rule: `≤ ${formatPercent(qualityThresholds.obstructed_max)}`,
                                            },
                                            {
                                                label: 'High quality',
                                                val: activeDesign.quality?.is_high_quality,
                                                pass:
                                                    (activeDesign.quality?.is_high_quality ?? 0) >=
                                                    qualityThresholds.is_high_quality,
                                                rule: `≥ ${formatPercent(qualityThresholds.is_high_quality)}`,
                                            },
                                        ] as const
                                    ).map((metric) => (
                                        <div
                                            key={metric.label}
                                            className="taste:flex taste:items-center taste:justify-between taste:rounded-md taste:border taste:border-border taste:px-3 taste:py-2 taste:text-xs"
                                        >
                                            <div>
                                                <div className="taste:text-muted-foreground">{metric.label}</div>
                                                <div className="taste:font-semibold taste:tabular-nums">
                                                    {formatPercent(metric.val)}
                                                </div>
                                            </div>
                                            <Badge variant={metric.pass ? 'success' : 'warning'}>{metric.rule}</Badge>
                                        </div>
                                    ))}
                                </div>
                            </CardContent>
                        </Card>

                        {/* Screenshot + Side Info */}
                        <div className="taste:grid taste:grid-cols-1 taste:gap-4 taste:xl:grid-cols-12">
                            <Card className="taste:xl:col-span-8">
                                <CardHeader className="taste:flex taste:flex-row taste:flex-wrap taste:items-center taste:justify-between taste:gap-2 taste:pb-3">
                                    <Tabs
                                        value={viewportTab}
                                        onValueChange={(v: string) => setViewportTab(v === 'mobile' ? 'mobile' : 'fold')}
                                    >
                                        <TabsList>
                                            <TabsTrigger value="fold">Fold (1440×900)</TabsTrigger>
                                            <TabsTrigger value="mobile">Mobile (390×844)</TabsTrigger>
                                        </TabsList>
                                    </Tabs>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        onClick={() => setFlyoutOpen(true)}
                                    >
                                        <Maximize2 className="taste:size-3.5" />
                                        Full page (Space)
                                    </Button>
                                </CardHeader>
                                <CardContent>
                                    <Tabs value={viewportTab}>
                                        <TabsContent value="fold" className="taste:mt-0">
                                            <div
                                                className="taste:overflow-hidden taste:rounded-lg taste:border taste:border-border"
                                                style={{ backgroundColor: activeDesign.bg_color }}
                                            >
                                                {activeDesign.fold_url ? (
                                                    <img
                                                        src={activeDesign.fold_url}
                                                        alt={`${activeDesign.site_name} fold`}
                                                        className="taste:h-auto taste:w-full"
                                                    />
                                                ) : (
                                                    <div className="taste:flex taste:h-56 taste:items-center taste:justify-center taste:text-sm taste:text-muted-foreground">
                                                        No fold screenshot.
                                                    </div>
                                                )}
                                            </div>
                                        </TabsContent>
                                        <TabsContent value="mobile" className="taste:mt-0">
                                            <div className="taste:flex taste:justify-center taste:rounded-lg taste:border taste:border-border taste:bg-muted/30 taste:p-3">
                                                {activeDesign.mobile_url ? (
                                                    <img
                                                        src={activeDesign.mobile_url}
                                                        alt={`${activeDesign.site_name} mobile`}
                                                        className="taste:max-h-[480px] taste:w-auto taste:max-w-[390px] taste:rounded-md taste:border taste:border-border"
                                                    />
                                                ) : (
                                                    <div className="taste:flex taste:h-56 taste:items-center taste:justify-center taste:text-sm taste:text-muted-foreground">
                                                        No mobile screenshot.
                                                    </div>
                                                )}
                                            </div>
                                        </TabsContent>
                                    </Tabs>
                                </CardContent>
                            </Card>

                            <div className="taste:flex taste:flex-col taste:gap-4 taste:xl:col-span-4">
                                <Card>
                                    <CardHeader className="taste:pb-2">
                                        <CardTitle className="taste:text-sm">Summary & notes</CardTitle>
                                    </CardHeader>
                                    <CardContent className="taste:flex taste:flex-col taste:gap-3">
                                        {activeDesign.summary_tags.length > 0 ? (
                                            <div className="taste:flex taste:flex-wrap taste:gap-1.5">
                                                {activeDesign.summary_tags.map((t) => (
                                                    <Badge key={t.key} variant="outline">
                                                        {t.label}
                                                    </Badge>
                                                ))}
                                            </div>
                                        ) : null}
                                        {activeDesign.description ? (
                                            <p className="taste:text-xs taste:leading-relaxed taste:text-muted-foreground">
                                                {activeDesign.description}
                                            </p>
                                        ) : null}
                                        <div>
                                            <Label className="taste:mb-1 taste:block taste:text-xs">
                                                Reviewer notes (optional)
                                            </Label>
                                            <Textarea
                                                rows={2}
                                                value={notes}
                                                onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
                                                    setNotes(e.target.value)
                                                }
                                                placeholder="Reason for decision..."
                                            />
                                        </div>
                                    </CardContent>
                                </Card>

                                <Card>
                                    <CardHeader className="taste:pb-2">
                                        <CardTitle className="taste:text-sm">Nearest designs</CardTitle>
                                        <CardDescription>Spot potential visual duplicates quickly</CardDescription>
                                    </CardHeader>
                                    <CardContent className="taste:flex taste:flex-col taste:gap-2">
                                        {activeDesign.similar_designs.length === 0 ? (
                                            <p className="taste:text-xs taste:text-muted-foreground">
                                                No similarity comparisons available yet.
                                            </p>
                                        ) : (
                                            activeDesign.similar_designs.map((sim) => (
                                                <div
                                                    key={sim.id}
                                                    className="taste:flex taste:items-center taste:justify-between taste:gap-2 taste:rounded-md taste:border taste:border-border taste:p-2 taste:text-xs"
                                                >
                                                    <div className="taste:min-w-0">
                                                        <div className="taste:truncate taste:font-medium">
                                                            {sim.site_name}
                                                        </div>
                                                        <div className="taste:truncate taste:text-[11px] taste:text-muted-foreground">
                                                            {(sim.similarity * 100).toFixed(1)}% {sim.similarity_kind === 'tags' ? 'tag match' : 'cosine'} · {sim.status}
                                                        </div>
                                                    </div>
                                                    <Button
                                                        type="button"
                                                        size="xs"
                                                        variant="outline"
                                                        onClick={() => submitDecision('duplicate', sim.id)}
                                                    >
                                                        Mark dup
                                                    </Button>
                                                </div>
                                            ))
                                        )}
                                    </CardContent>
                                </Card>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            <ScreenshotFlyout
                open={flyoutOpen}
                onClose={() => setFlyoutOpen(false)}
                title={activeDesign?.site_name ?? ''}
                subtitle={activeDesign?.url}
                imageUrl={activeDesign?.full_url ?? null}
                truncated={activeDesign?.full_truncated ?? false}
            />

            <Dialog open={duplicateDialogOpen} onOpenChange={setDuplicateDialogOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Mark as duplicate</DialogTitle>
                        <DialogDescription>
                            Choose the original design that {activeDesign?.site_name} duplicates.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="taste:flex taste:flex-col taste:gap-3">
                        <div>
                            <Label className="taste:mb-1 taste:block taste:text-xs">Search library</Label>
                            <Input
                                value={duplicateQuery}
                                onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                    void runDuplicateSearch(e.target.value)
                                }
                                placeholder="Search by site name or URL..."
                            />
                        </div>

                        <div className="taste:flex taste:max-h-56 taste:flex-col taste:gap-1 taste:overflow-y-auto taste:rounded-md taste:border taste:border-border taste:p-1.5">
                            {(searchResults.length > 0 ? searchResults : activeDesign?.similar_designs ?? []).map(
                                (cand) => (
                                    <button
                                        key={cand.id}
                                        type="button"
                                        onClick={() => setDuplicateOfId(cand.id)}
                                        className={`taste:flex taste:items-center taste:justify-between taste:gap-2 taste:rounded taste:px-2.5 taste:py-2 taste:text-left taste:text-xs ${
                                            duplicateOfId === cand.id
                                                ? 'taste:bg-accent-tint taste:font-medium'
                                                : 'taste:hover:bg-muted/50'
                                        }`}
                                    >
                                        <div className="taste:min-w-0">
                                            <div className="taste:truncate">{cand.site_name}</div>
                                            <div className="taste:truncate taste:text-[11px] taste:text-muted-foreground">
                                                {cand.url}
                                            </div>
                                        </div>
                                        {'similarity' in cand && typeof cand.similarity === 'number' ? (
                                            <Badge variant="outline" className="taste:shrink-0">
                                                {(cand.similarity * 100).toFixed(1)}%
                                            </Badge>
                                        ) : null}
                                    </button>
                                ),
                            )}
                            {searchResults.length === 0 && (activeDesign?.similar_designs.length ?? 0) === 0 ? (
                                <div className="taste:p-3 taste:text-center taste:text-xs taste:text-muted-foreground">
                                    Type above to search existing designs.
                                </div>
                            ) : null}
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            size="sm"
                            disabled={!duplicateOfId || submitting}
                            onClick={() => submitDecision('duplicate')}
                        >
                            Confirm duplicate
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
