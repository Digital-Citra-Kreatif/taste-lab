import { useMemo, useState } from 'react';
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
    PageHeader,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
    Tabs,
    TabsContent,
    TabsList,
    TabsTrigger,
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { RefreshCw, Search } from 'lucide-react';
import { formatShortDate } from '@/lib/libraryTypes.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

interface CoverageOptionRow {
    option: string;
    label: string;
    top_count: number;
    expected_count: number;
    target: number;
    is_gap: boolean;
    deficit: number;
}

interface CoreAttributeSection {
    key: string;
    label: string;
    group: string;
    kind: string;
    target: number;
    gap_count: number;
    options: CoverageOptionRow[];
}

interface SourceCoverageRow {
    id: string;
    name: string;
    kind: string;
    active: boolean;
    published_count: number;
    total_count: number;
    target: number;
    is_gap: boolean;
    deficit: number;
    last_crawled_at: string | null;
}

interface PcaPoint {
    id: string;
    site_name: string;
    url: string;
    visual_style: string;
    x: number;
    y: number;
}

interface PcaPayload {
    model: string;
    computed_at: string;
    count: number;
    dims: number;
    explained_variance: number[];
    points: PcaPoint[];
}

interface CoveragePageProps {
    coverage: {
        taxonomy_version: number;
        status_counts: Record<string, number>;
        total_designs: number;
        published_total: number;
        targets: {
            visual_style: number;
            core_option: number;
            industry: number;
            source: number;
        };
        core_attributes: CoreAttributeSection[];
        industries: CoverageOptionRow[];
        sources: SourceCoverageRow[];
    };
    pca: PcaPayload | null;
    pcaQueued: boolean;
    canManage: boolean;
}

const STYLE_PALETTE = [
    '#1f2937',
    '#b45309',
    '#0f766e',
    '#7c2d12',
    '#1d4ed8',
    '#6d28d9',
    '#be123c',
    '#4d7c0f',
    '#0369a1',
    '#9333ea',
    '#c2410c',
    '#374151',
    '#64748b',
];

export default function LibraryCoverage({ coverage, pca, pcaQueued, canManage }: CoveragePageProps) {
    useBreadcrumbs([
        { label: 'Library', href: adminUrl('taste/library') },
        { label: 'Coverage dashboard' },
    ]);

    const [activeTab, setActiveTab] = useState<'core' | 'industries' | 'sources' | 'map'>('core');
    const [hoveredPoint, setHoveredPoint] = useState<PcaPoint | null>(null);
    const [highlightedStyle, setHighlightedStyle] = useState<string | null>(null);

    const fillGap = (dimension: string, option: string, label: string) => {
        router.post(
            adminUrl('taste/library/coverage/fill-gap'),
            { dimension, option, label },
            { preserveScroll: true },
        );
    };

    const recomputePca = () => {
        router.post(adminUrl('taste/library/coverage/recompute-pca'), {}, { preserveScroll: true });
    };

    const styleColors = useMemo(() => {
        const map = new Map<string, string>();
        const visualAttr = coverage.core_attributes.find((a) => a.key === 'visual_style');
        let idx = 0;
        for (const opt of visualAttr?.options ?? []) {
            map.set(opt.option, STYLE_PALETTE[idx % STYLE_PALETTE.length] ?? '#64748b');
            idx++;
        }
        for (const pt of pca?.points ?? []) {
            if (!map.has(pt.visual_style)) {
                map.set(pt.visual_style, STYLE_PALETTE[idx % STYLE_PALETTE.length] ?? '#64748b');
                idx++;
            }
        }
        return map;
    }, [coverage.core_attributes, pca?.points]);

    const svgBounds = useMemo(() => {
        const points = pca?.points ?? [];
        if (points.length === 0) {
            return { minX: -1, maxX: 1, minY: -1, maxY: 1 };
        }
        let minX = Infinity;
        let maxX = -Infinity;
        let minY = Infinity;
        let maxY = -Infinity;
        for (const pt of points) {
            if (pt.x < minX) minX = pt.x;
            if (pt.x > maxX) maxX = pt.x;
            if (pt.y < minY) minY = pt.y;
            if (pt.y > maxY) maxY = pt.y;
        }
        const padX = Math.max(0.05, (maxX - minX) * 0.1);
        const padY = Math.max(0.05, (maxY - minY) * 0.1);
        return {
            minX: minX - padX,
            maxX: maxX + padX,
            minY: minY - padY,
            maxY: maxY + padY,
        };
    }, [pca?.points]);

    const projectCoord = (x: number, y: number) => {
        const w = 680;
        const h = 400;
        const pad = 28;
        const spanX = Math.max(1e-6, svgBounds.maxX - svgBounds.minX);
        const spanY = Math.max(1e-6, svgBounds.maxY - svgBounds.minY);
        const px = pad + ((x - svgBounds.minX) / spanX) * (w - pad * 2);
        const py = h - pad - ((y - svgBounds.minY) / spanY) * (h - pad * 2);
        return { cx: px, cy: py };
    };

    const renderCoverageBar = (row: CoverageOptionRow) => {
        const denom = Math.max(row.target, row.top_count, row.expected_count, 1);
        const topPct = Math.min(100, (row.top_count / denom) * 100);
        const targetPct = Math.min(100, (row.target / denom) * 100);

        return (
            <div className="taste:relative taste:h-2.5 taste:w-full taste:min-w-[100px] taste:overflow-hidden taste:rounded-full taste:bg-muted">
                <div
                    className={`taste:h-full taste:rounded-full ${
                        row.is_gap ? 'taste:bg-amber-500/85' : 'taste:bg-primary'
                    }`}
                    style={{ width: `${topPct}%` }}
                />
                <div
                    className="taste:absolute taste:inset-y-0 taste:w-0.5 taste:bg-foreground/60"
                    style={{ left: `${targetPct}%` }}
                    title={`Target: ${row.target}`}
                />
            </div>
        );
    };

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <PageHeader
                title="Coverage dashboard"
                back={{ href: adminUrl('taste/library'), label: 'Library' }}
                description={`Taxonomy v${coverage.taxonomy_version} · ${coverage.published_total.toLocaleString()} published of ${coverage.total_designs.toLocaleString()} total designs`}
                actions={
                    canManage ? (
                        <Button type="button" size="sm" variant="outline" onClick={recomputePca}>
                            <RefreshCw className="taste:size-4" />
                            Recompute 2-D map
                        </Button>
                    ) : undefined
                }
            />

            {/* Compact Status Summary Line */}
            <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-x-5 taste:gap-y-2 taste:rounded-lg taste:border taste:border-border taste:bg-card taste:px-4 taste:py-3 taste:text-xs">
                {Object.entries(coverage.status_counts).map(([status, count]) => (
                    <div key={status} className="taste:flex taste:items-center taste:gap-1.5">
                        <span className="taste:text-muted-foreground">{status}:</span>
                        <span className="taste:font-semibold taste:tabular-nums">{count.toLocaleString()}</span>
                    </div>
                ))}
            </div>

            <Tabs
                value={activeTab}
                onValueChange={(v: string) => setActiveTab(v as 'core' | 'industries' | 'sources' | 'map')}
            >
                <TabsList className="taste:w-full taste:justify-start taste:overflow-x-auto">
                    <TabsTrigger value="core">Core attributes</TabsTrigger>
                    <TabsTrigger value="industries">Industries</TabsTrigger>
                    <TabsTrigger value="sources">Sources</TabsTrigger>
                    <TabsTrigger value="map">2-D embedding map</TabsTrigger>
                </TabsList>

                <TabsContent value="core" className="taste:mt-4 taste:flex taste:flex-col taste:gap-4">
                    {coverage.core_attributes.map((section) => (
                        <Card key={section.key}>
                            <CardHeader className="taste:flex taste:flex-row taste:flex-wrap taste:items-center taste:justify-between taste:gap-2">
                                <div>
                                    <CardTitle className="taste:text-base">{section.label}</CardTitle>
                                    <CardDescription>
                                        Target: {section.target} published designs per option · {section.gap_count} gap
                                        {section.gap_count === 1 ? '' : 's'}
                                    </CardDescription>
                                </div>
                                {section.gap_count > 0 ? (
                                    <Badge variant="warning">{section.gap_count} below target</Badge>
                                ) : (
                                    <Badge variant="success">Target met</Badge>
                                )}
                            </CardHeader>
                            <CardContent className="taste:overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Option</TableHead>
                                            <TableHead>Top count</TableHead>
                                            <TableHead>Expected</TableHead>
                                            <TableHead className="taste:hidden taste:sm:table-cell">Progress</TableHead>
                                            <TableHead className="taste:text-right">Action</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {section.options.map((row) => (
                                            <TableRow
                                                key={row.option}
                                                className={row.is_gap ? 'taste:bg-amber-500/5' : undefined}
                                            >
                                                <TableCell>
                                                    <div className="taste:flex taste:items-center taste:gap-2">
                                                        <span className="taste:font-medium">{row.label}</span>
                                                        {row.is_gap ? (
                                                            <Badge variant="warning">-{row.deficit}</Badge>
                                                        ) : null}
                                                    </div>
                                                </TableCell>
                                                <TableCell className="taste:tabular-nums">
                                                    {row.top_count} / {row.target}
                                                </TableCell>
                                                <TableCell className="taste:tabular-nums taste:text-muted-foreground">
                                                    {row.expected_count.toFixed(1)}
                                                </TableCell>
                                                <TableCell className="taste:hidden taste:sm:table-cell">
                                                    {renderCoverageBar(row)}
                                                </TableCell>
                                                <TableCell className="taste:text-right">
                                                    {canManage && row.is_gap ? (
                                                        <Button
                                                            type="button"
                                                            size="xs"
                                                            variant="outline"
                                                            onClick={() =>
                                                                fillGap(section.key, row.option, row.label)
                                                            }
                                                        >
                                                            <Search className="taste:size-3" />
                                                            Fill gap
                                                        </Button>
                                                    ) : (
                                                        <span className="taste:text-xs taste:text-muted-foreground">
                                                            {row.is_gap ? 'Gap' : 'OK'}
                                                        </span>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </CardContent>
                        </Card>
                    ))}
                </TabsContent>

                <TabsContent value="industries" className="taste:mt-4">
                    <Card>
                        <CardHeader>
                            <CardTitle>Coverage per industry</CardTitle>
                            <CardDescription>
                                Target: {coverage.targets.industry} published designs per industry.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="taste:overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Industry</TableHead>
                                        <TableHead>Top count</TableHead>
                                        <TableHead>Expected</TableHead>
                                        <TableHead className="taste:hidden taste:sm:table-cell">Progress</TableHead>
                                        <TableHead className="taste:text-right">Action</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {coverage.industries.map((row) => (
                                        <TableRow
                                            key={row.option}
                                            className={row.is_gap ? 'taste:bg-amber-500/5' : undefined}
                                        >
                                            <TableCell className="taste:font-medium">{row.label}</TableCell>
                                            <TableCell className="taste:tabular-nums">
                                                {row.top_count} / {row.target}
                                            </TableCell>
                                            <TableCell className="taste:tabular-nums taste:text-muted-foreground">
                                                {row.expected_count.toFixed(1)}
                                            </TableCell>
                                            <TableCell className="taste:hidden taste:sm:table-cell">
                                                {renderCoverageBar(row)}
                                            </TableCell>
                                            <TableCell className="taste:text-right">
                                                {canManage && row.is_gap ? (
                                                    <Button
                                                        type="button"
                                                        size="xs"
                                                        variant="outline"
                                                        onClick={() => fillGap('industry', row.option, row.label)}
                                                    >
                                                        <Search className="taste:size-3" />
                                                        Fill gap
                                                    </Button>
                                                ) : (
                                                    <span className="taste:text-xs taste:text-muted-foreground">
                                                        {row.is_gap ? 'Gap' : 'OK'}
                                                    </span>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>
                </TabsContent>

                <TabsContent value="sources" className="taste:mt-4">
                    <Card>
                        <CardHeader>
                            <CardTitle>Coverage per source</CardTitle>
                            <CardDescription>
                                Target: {coverage.targets.source} published designs per source.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="taste:overflow-x-auto">
                            {coverage.sources.length === 0 ? (
                                <p className="taste:text-sm taste:text-muted-foreground">No sources configured yet.</p>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Source</TableHead>
                                            <TableHead>Kind</TableHead>
                                            <TableHead>Published / Total</TableHead>
                                            <TableHead>Last crawled</TableHead>
                                            <TableHead className="taste:text-right">Status</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {coverage.sources.map((src) => (
                                            <TableRow
                                                key={src.id}
                                                className={src.is_gap ? 'taste:bg-amber-500/5' : undefined}
                                            >
                                                <TableCell className="taste:font-medium">{src.name}</TableCell>
                                                <TableCell>
                                                    <Badge variant="outline">{src.kind}</Badge>
                                                </TableCell>
                                                <TableCell className="taste:tabular-nums">
                                                    {src.published_count} / {src.total_count} (target {src.target})
                                                </TableCell>
                                                <TableCell className="taste:text-xs taste:text-muted-foreground">
                                                    {formatShortDate(src.last_crawled_at)}
                                                </TableCell>
                                                <TableCell className="taste:text-right">
                                                    <Badge variant={src.is_gap ? 'warning' : 'success'}>
                                                        {src.is_gap ? `-${src.deficit}` : 'OK'}
                                                    </Badge>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>

                <TabsContent value="map" className="taste:mt-4">
                    <Card>
                        <CardHeader className="taste:flex taste:flex-row taste:flex-wrap taste:items-center taste:justify-between taste:gap-2">
                            <div>
                                <CardTitle>2-D image embedding map (PCA)</CardTitle>
                                <CardDescription>
                                    {pca
                                        ? `${pca.count} published designs · Model ${pca.model} · PC1 ${((pca.explained_variance[0] ?? 0) * 100).toFixed(1)}% / PC2 ${((pca.explained_variance[1] ?? 0) * 100).toFixed(1)}% variance`
                                        : pcaQueued
                                          ? 'PCA computation queued in background — refresh shortly.'
                                          : 'No image embeddings available yet.'}
                                </CardDescription>
                            </div>
                            {pca?.computed_at ? (
                                <span className="taste:text-xs taste:text-muted-foreground">
                                    Computed {formatShortDate(pca.computed_at)}
                                </span>
                            ) : null}
                        </CardHeader>
                        <CardContent className="taste:flex taste:flex-col taste:gap-4">
                            {!pca || pca.points.length === 0 ? (
                                <div className="taste:flex taste:h-64 taste:items-center taste:justify-center taste:rounded-lg taste:border taste:border-dashed taste:border-border taste:text-sm taste:text-muted-foreground">
                                    {pcaQueued
                                        ? 'PCA job queued — reload this page once the worker finishes.'
                                        : 'No published designs with image embeddings yet.'}
                                </div>
                            ) : (
                                <>
                                    <div className="taste:relative taste:overflow-hidden taste:rounded-lg taste:border taste:border-border taste:bg-card">
                                        <svg
                                            viewBox="0 0 680 400"
                                            className="taste:h-auto taste:w-full"
                                            role="img"
                                            aria-label="2-D PCA scatter plot of design image embeddings"
                                        >
                                            <line
                                                x1="28"
                                                y1="200"
                                                x2="652"
                                                y2="200"
                                                stroke="currentColor"
                                                strokeOpacity="0.1"
                                                strokeDasharray="4 4"
                                            />
                                            <line
                                                x1="340"
                                                y1="28"
                                                x2="340"
                                                y2="372"
                                                stroke="currentColor"
                                                strokeOpacity="0.1"
                                                strokeDasharray="4 4"
                                            />
                                            {pca.points.map((pt) => {
                                                const { cx, cy } = projectCoord(pt.x, pt.y);
                                                const color = styleColors.get(pt.visual_style) ?? '#64748b';
                                                const dimmed =
                                                    highlightedStyle !== null && pt.visual_style !== highlightedStyle;
                                                return (
                                                    <circle
                                                        key={pt.id}
                                                        cx={cx}
                                                        cy={cy}
                                                        r={hoveredPoint?.id === pt.id ? 6.5 : 4.5}
                                                        fill={color}
                                                        fillOpacity={dimmed ? 0.16 : 0.85}
                                                        stroke="#ffffff"
                                                        strokeWidth="1"
                                                        className="taste:cursor-pointer"
                                                        onMouseEnter={() => setHoveredPoint(pt)}
                                                        onMouseLeave={() => setHoveredPoint(null)}
                                                        onClick={() =>
                                                            router.visit(adminUrl(`taste/library/designs/${pt.id}`))
                                                        }
                                                    />
                                                );
                                            })}
                                        </svg>

                                        {hoveredPoint ? (
                                            <div className="taste:pointer-events-none taste:absolute taste:top-3 taste:left-3 taste:rounded-md taste:border taste:border-border taste:bg-popover/95 taste:px-3 taste:py-2 taste:text-xs taste:shadow-sm">
                                                <div className="taste:font-semibold">{hoveredPoint.site_name}</div>
                                                <div className="taste:text-muted-foreground">
                                                    {hoveredPoint.visual_style} · ({hoveredPoint.x.toFixed(2)},{' '}
                                                    {hoveredPoint.y.toFixed(2)})
                                                </div>
                                            </div>
                                        ) : null}
                                    </div>

                                    {/* Visual Style Legend */}
                                    <div className="taste:flex taste:flex-wrap taste:gap-2">
                                        {Array.from(styleColors.entries()).map(([style, color]) => {
                                            const active = highlightedStyle === style;
                                            return (
                                                <button
                                                    key={style}
                                                    type="button"
                                                    onClick={() =>
                                                        setHighlightedStyle((prev) => (prev === style ? null : style))
                                                    }
                                                    className={`taste:inline-flex taste:items-center taste:gap-1.5 taste:rounded-full taste:border taste:px-2.5 taste:py-1 taste:text-xs ${
                                                        active
                                                            ? 'taste:border-primary taste:bg-accent-tint taste:font-medium'
                                                            : 'taste:border-border taste:hover:bg-muted/50'
                                                    }`}
                                                >
                                                    <span
                                                        className="taste:inline-block taste:size-2.5 taste:rounded-full"
                                                        style={{ backgroundColor: color }}
                                                    />
                                                    <span>{style}</span>
                                                </button>
                                            );
                                        })}
                                    </div>
                                </>
                            )}
                        </CardContent>
                    </Card>
                </TabsContent>
            </Tabs>
        </div>
    );
}
