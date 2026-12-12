import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Badge,
    Button,
    Card,
    CardContent,
    Checkbox,
    DatePicker,
    Input,
    Label,
    PageHeader,
    SearchInput,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { ExternalLink, Filter, Plus, RotateCcw, SlidersHorizontal, X } from 'lucide-react';
import { DesignStatusBadge } from '@/components/library/StatusBadge.tsx';
import {
    formatPercent,
    formatShortDate,
    STEP_LABELS,
    type DesignCardItem,
    type LibrarySourceSummary,
    type PaginationMeta,
    type SelectOption,
    type TaxonomyAttributeDef,
} from '@/lib/libraryTypes.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

interface AttrFilterValue {
    value?: string;
    min?: string;
    max?: string;
    min_probability?: string;
}

interface FiltersState {
    q: string;
    status: string;
    source_id: string;
    source_kind: string;
    industry: string;
    min_quality: string;
    min_finished_site: string;
    max_obstructed: string;
    captured_from: string;
    captured_to: string;
    sort: string;
    per_page: number;
    attrs: Record<string, AttrFilterValue>;
}

interface LibraryIndexProps {
    designs: PaginationMeta<DesignCardItem>;
    filters: FiltersState;
    taxonomyVersion: number;
    taxonomyAttributes: TaxonomyAttributeDef[];
    sources: LibrarySourceSummary[];
    statuses: SelectOption[];
    sourceKinds: SelectOption[];
    canManage: boolean;
    curationSteps: string[];
}

export default function LibraryIndex({
    designs,
    filters,
    taxonomyVersion,
    taxonomyAttributes,
    sources,
    statuses,
    sourceKinds,
    canManage,
    curationSteps,
}: LibraryIndexProps) {
    useBreadcrumbs([{ label: 'Library' }]);

    const [showAdvanced, setShowAdvanced] = useState<boolean>(
        Boolean(
            filters.min_quality ||
                filters.min_finished_site ||
                filters.max_obstructed ||
                filters.captured_from ||
                filters.captured_to ||
                Object.keys(filters.attrs || {}).length > 0,
        ),
    );
    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    const [bulkStatus, setBulkStatus] = useState<string>('published');
    const [bulkStep, setBulkStep] = useState<string>('all');
    const [bulkBusy, setBulkBusy] = useState<boolean>(false);

    // Local draft for adding a new taxonomy attribute filter
    const [draftAttrKey, setDraftAttrKey] = useState<string>(taxonomyAttributes[0]?.key ?? '');
    const [draftChoiceVal, setDraftChoiceVal] = useState<string>('');
    const [draftMin, setDraftMin] = useState<string>('');
    const [draftMax, setDraftMax] = useState<string>('');
    const [draftTagProb, setDraftTagProb] = useState<string>('0.7');

    const attributesByKey = useMemo(() => {
        const map = new Map<string, TaxonomyAttributeDef>();
        for (const attr of taxonomyAttributes) {
            map.set(attr.key, attr);
        }
        return map;
    }, [taxonomyAttributes]);

    const industryOptions = attributesByKey.get('industry')?.options ?? {};
    const draftAttrDef = attributesByKey.get(draftAttrKey);

    const visitWithFilters = (patch: Partial<FiltersState>) => {
        const next: FiltersState = {
            ...filters,
            ...patch,
        };

        const params: Record<string, unknown> = {};
        if (next.q) params.q = next.q;
        if (next.status && next.status !== 'all') params.status = next.status;
        if (next.source_id) params.source_id = next.source_id;
        if (next.source_kind) params.source_kind = next.source_kind;
        if (next.industry) params.industry = next.industry;
        if (next.min_quality) params.min_quality = next.min_quality;
        if (next.min_finished_site) params.min_finished_site = next.min_finished_site;
        if (next.max_obstructed) params.max_obstructed = next.max_obstructed;
        if (next.captured_from) params.captured_from = next.captured_from;
        if (next.captured_to) params.captured_to = next.captured_to;
        if (next.sort && next.sort !== 'newest') params.sort = next.sort;
        if (next.per_page && next.per_page !== 24) params.per_page = next.per_page;
        if (next.attrs && Object.keys(next.attrs).length > 0) params.attrs = next.attrs;

        router.get(adminUrl('taste/library'), params as never, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const handleResetFilters = () => {
        setSelectedIds([]);
        router.get(adminUrl('taste/library'), {}, { preserveScroll: true });
    };

    const handleAddAttrFilter = () => {
        if (!draftAttrDef) {
            return;
        }

        const nextAttrs = { ...(filters.attrs || {}) };

        if (draftAttrDef.kind === 'choice') {
            if (!draftChoiceVal) return;
            nextAttrs[draftAttrDef.key] = { value: draftChoiceVal };
        } else if (draftAttrDef.kind === 'tag') {
            if (!draftTagProb) return;
            nextAttrs[draftAttrDef.key] = { min_probability: draftTagProb };
        } else {
            if (!draftMin && !draftMax) return;
            nextAttrs[draftAttrDef.key] = {
                ...(draftMin ? { min: draftMin } : {}),
                ...(draftMax ? { max: draftMax } : {}),
            };
        }

        setDraftChoiceVal('');
        setDraftMin('');
        setDraftMax('');
        visitWithFilters({ attrs: nextAttrs });
    };

    const removeAttrFilter = (key: string) => {
        const nextAttrs = { ...(filters.attrs || {}) };
        delete nextAttrs[key];
        visitWithFilters({ attrs: nextAttrs });
    };

    const pageIds = useMemo(() => designs.data.map((d) => d.id), [designs.data]);
    const allOnPageSelected = pageIds.length > 0 && pageIds.every((id) => selectedIds.includes(id));

    const toggleSelectAll = (checked: boolean) => {
        if (checked) {
            setSelectedIds((prev) => Array.from(new Set([...prev, ...pageIds])));
        } else {
            setSelectedIds((prev) => prev.filter((id) => !pageIds.includes(id)));
        }
    };

    const toggleOne = (id: string, checked: boolean) => {
        setSelectedIds((prev) => (checked ? Array.from(new Set([...prev, id])) : prev.filter((x) => x !== id)));
    };

    const runBulkStatus = () => {
        if (selectedIds.length === 0) return;
        setBulkBusy(true);
        router.post(
            adminUrl('taste/library/bulk-status'),
            { design_ids: selectedIds, status: bulkStatus },
            {
                preserveScroll: true,
                onFinish: () => {
                    setBulkBusy(false);
                    setSelectedIds([]);
                },
            },
        );
    };

    const runBulkRerun = () => {
        if (selectedIds.length === 0) return;
        setBulkBusy(true);
        router.post(
            adminUrl('taste/library/bulk-rerun'),
            { design_ids: selectedIds, step: bulkStep },
            {
                preserveScroll: true,
                onFinish: () => {
                    setBulkBusy(false);
                    setSelectedIds([]);
                },
            },
        );
    };

    const activeAttrEntries = Object.entries(filters.attrs || {});
    const hasAnyFilter = Boolean(
        filters.q ||
            (filters.status && filters.status !== 'all') ||
            filters.source_id ||
            filters.source_kind ||
            filters.industry ||
            filters.min_quality ||
            filters.min_finished_site ||
            filters.max_obstructed ||
            filters.captured_from ||
            filters.captured_to ||
            activeAttrEntries.length > 0,
    );

    const headerMenu = [
        { label: 'Coverage dashboard', href: adminUrl('taste/library/coverage') },
        ...(canManage
            ? [
                  { label: 'Review queue', href: adminUrl('taste/library/review-queue') },
                  { label: 'Sources & crawls', href: adminUrl('taste/library/sources') },
              ]
            : []),
    ];

    return (
        <div className="taste:flex taste:flex-col taste:gap-5">
            <DemoModeBadge />
            <PageHeader
                title="Design library"
                description={`${designs.total.toLocaleString()} reference site${designs.total === 1 ? '' : 's'} · Taxonomy v${taxonomyVersion}`}
                menu={headerMenu}
                primary={
                    canManage ? (
                        <Button asChild size="sm">
                            <Link href={adminUrl('taste/library/sources')}>Add URLs & sources</Link>
                        </Button>
                    ) : undefined
                }
            />

            {/* Filter Toolbar */}
            <Card>
                <CardContent className="taste:flex taste:flex-col taste:gap-3 taste:pt-5">
                    <div className="taste:flex taste:flex-col taste:gap-2 taste:sm:flex-row taste:sm:flex-wrap taste:sm:items-center">
                        <div className="taste:min-w-0 taste:flex-1 taste:sm:min-w-[220px]">
                            <SearchInput
                                value={filters.q}
                                onSearch={(q) => visitWithFilters({ q })}
                                placeholder="Search site name, URL, or description..."
                                aria-label="Search designs"
                            />
                        </div>

                        <div className="taste:grid taste:grid-cols-2 taste:gap-2 taste:sm:flex taste:sm:flex-wrap taste:sm:items-center">
                            <Select
                                value={filters.status || 'all'}
                                onValueChange={(v: string) => visitWithFilters({ status: v })}
                            >
                                <SelectTrigger className="taste:w-full taste:sm:w-[140px]" aria-label="Status filter">
                                    <SelectValue placeholder="Status" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All statuses</SelectItem>
                                    {statuses.map((s) => (
                                        <SelectItem key={s.value} value={s.value}>
                                            {s.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            <Select
                                value={filters.source_id || '__all__'}
                                onValueChange={(v: string) =>
                                    visitWithFilters({ source_id: v === '__all__' ? '' : v })
                                }
                            >
                                <SelectTrigger className="taste:w-full taste:sm:w-[160px]" aria-label="Source filter">
                                    <SelectValue placeholder="Source" />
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
                                value={filters.source_kind || '__all__'}
                                onValueChange={(v: string) =>
                                    visitWithFilters({ source_kind: v === '__all__' ? '' : v })
                                }
                            >
                                <SelectTrigger
                                    className="taste:w-full taste:sm:w-[140px]"
                                    aria-label="Source kind filter"
                                >
                                    <SelectValue placeholder="Kind" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="__all__">All kinds</SelectItem>
                                    {sourceKinds.map((k) => (
                                        <SelectItem key={k.value} value={k.value}>
                                            {k.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            <Select
                                value={filters.industry || '__all__'}
                                onValueChange={(v: string) =>
                                    visitWithFilters({ industry: v === '__all__' ? '' : v })
                                }
                            >
                                <SelectTrigger
                                    className="taste:w-full taste:sm:w-[175px]"
                                    aria-label="Industry filter"
                                >
                                    <SelectValue placeholder="Industry" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="__all__">All industries</SelectItem>
                                    {Object.entries(industryOptions).map(([key, label]) => (
                                        <SelectItem key={key} value={key}>
                                            {label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            <Select
                                value={filters.sort || 'newest'}
                                onValueChange={(v: string) => visitWithFilters({ sort: v })}
                            >
                                <SelectTrigger className="taste:w-full taste:sm:w-[160px]" aria-label="Sort order">
                                    <SelectValue placeholder="Sort" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="newest">Newest added</SelectItem>
                                    <SelectItem value="oldest">Oldest added</SelectItem>
                                    <SelectItem value="captured_desc">Recently captured</SelectItem>
                                    <SelectItem value="quality_desc">Highest quality</SelectItem>
                                    <SelectItem value="site_name_asc">Site name A–Z</SelectItem>
                                </SelectContent>
                            </Select>

                            <Button
                                type="button"
                                variant={showAdvanced ? 'secondary' : 'outline'}
                                size="sm"
                                onClick={() => setShowAdvanced((v) => !v)}
                                className="taste:w-full taste:sm:w-auto"
                            >
                                <SlidersHorizontal className="taste:size-4" />
                                Attributes & quality
                            </Button>
                        </div>
                    </div>

                    {showAdvanced ? (
                        <div className="taste:flex taste:flex-col taste:gap-4 taste:border-t taste:border-border taste:pt-4">
                            <div className="taste:grid taste:grid-cols-1 taste:gap-3 taste:sm:grid-cols-2 taste:lg:grid-cols-5">
                                <div>
                                    <Label className="taste:mb-1 taste:block taste:text-xs">Min high quality (0–1)</Label>
                                    <Input
                                        type="number"
                                        min="0"
                                        max="1"
                                        step="0.05"
                                        placeholder="e.g. 0.60"
                                        value={filters.min_quality}
                                        onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                            visitWithFilters({ min_quality: e.target.value })
                                        }
                                    />
                                </div>
                                <div>
                                    <Label className="taste:mb-1 taste:block taste:text-xs">
                                        Min finished site (0–1)
                                    </Label>
                                    <Input
                                        type="number"
                                        min="0"
                                        max="1"
                                        step="0.05"
                                        placeholder="e.g. 0.85"
                                        value={filters.min_finished_site}
                                        onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                            visitWithFilters({ min_finished_site: e.target.value })
                                        }
                                    />
                                </div>
                                <div>
                                    <Label className="taste:mb-1 taste:block taste:text-xs">Max obstructed (0–1)</Label>
                                    <Input
                                        type="number"
                                        min="0"
                                        max="1"
                                        step="0.05"
                                        placeholder="e.g. 0.30"
                                        value={filters.max_obstructed}
                                        onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                            visitWithFilters({ max_obstructed: e.target.value })
                                        }
                                    />
                                </div>
                                <div>
                                    <Label className="taste:mb-1 taste:block taste:text-xs">Captured from</Label>
                                    <DatePicker
                                        value={filters.captured_from || null}
                                        onChange={(val) => visitWithFilters({ captured_from: val ?? '' })}
                                        placeholder="Start date"
                                    />
                                </div>
                                <div>
                                    <Label className="taste:mb-1 taste:block taste:text-xs">Captured to</Label>
                                    <DatePicker
                                        value={filters.captured_to || null}
                                        onChange={(val) => visitWithFilters({ captured_to: val ?? '' })}
                                        placeholder="End date"
                                    />
                                </div>
                            </div>

                            {/* Dynamic Taxonomy Attribute Filter Builder */}
                            <div className="taste:flex taste:flex-col taste:gap-2 taste:rounded-lg taste:border taste:border-border taste:bg-muted/30 taste:p-3">
                                <div className="taste:flex taste:items-center taste:gap-1.5 taste:text-xs taste:font-medium taste:text-muted-foreground">
                                    <Filter className="taste:size-3.5" />
                                    Filter by any taxonomy attribute (manual overrides take precedence)
                                </div>
                                <div className="taste:flex taste:flex-col taste:gap-2 taste:sm:flex-row taste:sm:items-end">
                                    <div className="taste:flex-1">
                                        <Label className="taste:mb-1 taste:block taste:text-xs">Attribute</Label>
                                        <Select
                                            value={draftAttrKey}
                                            onValueChange={(v: string) => {
                                                setDraftAttrKey(v);
                                                setDraftChoiceVal('');
                                                setDraftMin('');
                                                setDraftMax('');
                                            }}
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Choose attribute" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {taxonomyAttributes.map((attr) => (
                                                    <SelectItem key={attr.key} value={attr.key}>
                                                        {attr.group} · {attr.label} ({attr.kind})
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    {draftAttrDef?.kind === 'choice' ? (
                                        <div className="taste:flex-1">
                                            <Label className="taste:mb-1 taste:block taste:text-xs">Option</Label>
                                            <Select value={draftChoiceVal} onValueChange={setDraftChoiceVal}>
                                                <SelectTrigger>
                                                    <SelectValue placeholder="Select option" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {Object.entries(draftAttrDef.options ?? {}).map(([k, lbl]) => (
                                                        <SelectItem key={k} value={k}>
                                                            {lbl}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                    ) : null}

                                    {draftAttrDef?.kind === 'tag' ? (
                                        <div className="taste:w-full taste:sm:w-44">
                                            <Label className="taste:mb-1 taste:block taste:text-xs">
                                                Min probability (0–1)
                                            </Label>
                                            <Input
                                                type="number"
                                                min="0"
                                                max="1"
                                                step="0.05"
                                                value={draftTagProb}
                                                onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                                    setDraftTagProb(e.target.value)
                                                }
                                            />
                                        </div>
                                    ) : null}

                                    {draftAttrDef?.kind === 'score' || draftAttrDef?.kind === 'measured' ? (
                                        <>
                                            <div className="taste:w-full taste:sm:w-32">
                                                <Label className="taste:mb-1 taste:block taste:text-xs">
                                                    Min ({draftAttrDef.scale?.min ?? '—'})
                                                </Label>
                                                <Input
                                                    type="number"
                                                    step="any"
                                                    value={draftMin}
                                                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                                        setDraftMin(e.target.value)
                                                    }
                                                />
                                            </div>
                                            <div className="taste:w-full taste:sm:w-32">
                                                <Label className="taste:mb-1 taste:block taste:text-xs">
                                                    Max ({draftAttrDef.scale?.max ?? '—'})
                                                </Label>
                                                <Input
                                                    type="number"
                                                    step="any"
                                                    value={draftMax}
                                                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                                                        setDraftMax(e.target.value)
                                                    }
                                                />
                                            </div>
                                        </>
                                    ) : null}

                                    <Button type="button" size="sm" variant="outline" onClick={handleAddAttrFilter}>
                                        <Plus className="taste:size-4" />
                                        Apply filter
                                    </Button>
                                </div>
                            </div>
                        </div>
                    ) : null}

                    {/* Active Attribute Filter Chips + Reset */}
                    {(activeAttrEntries.length > 0 || hasAnyFilter) && (
                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                            {activeAttrEntries.map(([key, val]) => {
                                const def = attributesByKey.get(key);
                                const label = def?.label ?? key;
                                let summary = '';
                                if (val.value) {
                                    summary = def?.options?.[val.value] ?? val.value;
                                } else if (val.min_probability) {
                                    summary = `P ≥ ${val.min_probability}`;
                                } else {
                                    summary = `${val.min ?? '−∞'} .. ${val.max ?? '+∞'}`;
                                }

                                return (
                                    <Badge key={key} variant="secondary" className="taste:gap-1.5 taste:pr-1">
                                        <span>
                                            {label}: <strong>{summary}</strong>
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => removeAttrFilter(key)}
                                            aria-label={`Remove ${label} filter`}
                                            className="taste:rounded-full taste:p-0.5 taste:hover:bg-accent"
                                        >
                                            <X className="taste:size-3" />
                                        </button>
                                    </Badge>
                                );
                            })}

                            {hasAnyFilter ? (
                                <Button type="button" size="xs" variant="ghost" onClick={handleResetFilters}>
                                    <RotateCcw className="taste:size-3" />
                                    Clear all filters
                                </Button>
                            ) : null}
                        </div>
                    )}
                </CardContent>
            </Card>

            {/* Bulk Actions Toolbar (Admin Only) */}
            {canManage && designs.data.length > 0 ? (
                <div className="taste:flex taste:flex-col taste:gap-3 taste:rounded-lg taste:border taste:border-border taste:bg-card taste:px-4 taste:py-3 taste:sm:flex-row taste:sm:flex-wrap taste:sm:items-center taste:sm:justify-between">
                    <div className="taste:flex taste:items-center taste:gap-3">
                        <label className="taste:flex taste:cursor-pointer taste:items-center taste:gap-2 taste:text-sm">
                            <Checkbox
                                checked={allOnPageSelected}
                                onCheckedChange={(checked: boolean | 'indeterminate') =>
                                    toggleSelectAll(checked === true)
                                }
                            />
                            <span>Select page ({designs.data.length})</span>
                        </label>
                        {selectedIds.length > 0 ? (
                            <span className="taste:text-xs taste:font-medium taste:text-muted-foreground">
                                {selectedIds.length} selected
                            </span>
                        ) : null}
                    </div>

                    {selectedIds.length > 0 ? (
                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                            <Select value={bulkStatus} onValueChange={setBulkStatus}>
                                <SelectTrigger className="taste:h-8 taste:w-[140px]">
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
                            <Button type="button" size="sm" variant="outline" disabled={bulkBusy} onClick={runBulkStatus}>
                                Set status
                            </Button>

                            <Select value={bulkStep} onValueChange={setBulkStep}>
                                <SelectTrigger className="taste:h-8 taste:w-[165px]">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {curationSteps.map((step) => (
                                        <SelectItem key={step} value={step}>
                                            {STEP_LABELS[step] ?? step}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Button type="button" size="sm" disabled={bulkBusy} onClick={runBulkRerun}>
                                Re-run step
                            </Button>
                        </div>
                    ) : null}
                </div>
            ) : null}

            {/* Designs Grid */}
            {designs.data.length === 0 ? (
                <Card>
                    <CardContent className="taste:py-12 taste:text-center taste:text-sm taste:text-muted-foreground">
                        No designs match the current filters.
                    </CardContent>
                </Card>
            ) : (
                <div className="taste:grid taste:grid-cols-1 taste:gap-4 taste:sm:grid-cols-2 taste:lg:grid-cols-3 taste:xl:grid-cols-4">
                    {designs.data.map((design) => {
                        const isSelected = selectedIds.includes(design.id);
                        const previewSrc = design.thumb_url ?? design.fold_url;

                        return (
                            <Card
                                key={design.id}
                                className={`taste:flex taste:flex-col taste:overflow-hidden taste:transition-shadow taste:hover:shadow-card ${
                                    isSelected ? 'taste:ring-2 taste:ring-primary' : ''
                                }`}
                            >
                                <div
                                    className="taste:relative taste:aspect-[16/10] taste:w-full taste:overflow-hidden taste:border-b taste:border-border"
                                    style={{ backgroundColor: design.bg_color }}
                                >
                                    <Link
                                        href={adminUrl(`taste/library/designs/${design.id}`)}
                                        className="taste:block taste:h-full taste:w-full"
                                    >
                                        {previewSrc ? (
                                            <img
                                                src={previewSrc}
                                                alt={`${design.site_name} thumbnail`}
                                                loading="lazy"
                                                className="taste:h-full taste:w-full taste:object-cover taste:object-top"
                                            />
                                        ) : (
                                            <div className="taste:flex taste:h-full taste:w-full taste:items-center taste:justify-center taste:text-xs taste:text-muted-foreground">
                                                Not captured
                                            </div>
                                        )}
                                    </Link>

                                    {canManage ? (
                                        <div className="taste:absolute taste:top-2 taste:left-2 taste:rounded taste:bg-background/90 taste:p-1 taste:shadow-xs">
                                            <Checkbox
                                                checked={isSelected}
                                                onCheckedChange={(checked: boolean | 'indeterminate') =>
                                                    toggleOne(design.id, checked === true)
                                                }
                                                aria-label={`Select ${design.site_name}`}
                                            />
                                        </div>
                                    ) : null}

                                    <div className="taste:absolute taste:top-2 taste:right-2 taste:flex taste:items-center taste:gap-1">
                                        {design.has_manual_overrides ? (
                                            <Badge variant="default">manual</Badge>
                                        ) : null}
                                        <DesignStatusBadge status={design.status} />
                                    </div>
                                </div>

                                <CardContent className="taste:flex taste:flex-1 taste:flex-col taste:justify-between taste:gap-3 taste:pt-3.5">
                                    <div className="taste:flex taste:flex-col taste:gap-1.5">
                                        <div className="taste:flex taste:items-start taste:justify-between taste:gap-2">
                                            <Link
                                                href={adminUrl(`taste/library/designs/${design.id}`)}
                                                className="taste:truncate taste:text-sm taste:font-semibold taste:text-foreground taste:hover:underline"
                                            >
                                                {design.site_name}
                                            </Link>
                                            <a
                                                href={design.url}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="taste:shrink-0 taste:text-muted-foreground taste:hover:text-foreground"
                                                title={design.url}
                                                aria-label={`Open ${design.site_name} in new tab`}
                                            >
                                                <ExternalLink className="taste:size-3.5" />
                                            </a>
                                        </div>

                                        <div className="taste:truncate taste:text-xs taste:text-muted-foreground">
                                            {design.host}
                                            {design.industry_label ? ` · ${design.industry_label}` : ''}
                                        </div>

                                        {design.summary_tags.length > 0 ? (
                                            <div className="taste:mt-1 taste:flex taste:flex-wrap taste:gap-1">
                                                {design.summary_tags.map((tag) => (
                                                    <Badge key={tag.key} variant="outline" className="taste:text-[11px]">
                                                        {tag.label}
                                                    </Badge>
                                                ))}
                                            </div>
                                        ) : null}
                                    </div>

                                    <div className="taste:flex taste:items-center taste:justify-between taste:border-t taste:border-border/60 taste:pt-2 taste:text-xs taste:text-muted-foreground">
                                        <span className="taste:truncate">
                                            {design.source?.name ?? design.source_kind ?? '—'}
                                        </span>
                                        <span className="taste:shrink-0 taste:tabular-nums">
                                            Q {formatPercent(design.quality?.is_high_quality)} ·{' '}
                                            {formatShortDate(design.captured_at ?? design.created_at)}
                                        </span>
                                    </div>
                                </CardContent>
                            </Card>
                        );
                    })}
                </div>
            )}

            {/* Pagination */}
            {designs.last_page > 1 ? (
                <div className="taste:flex taste:flex-col taste:items-center taste:justify-between taste:gap-3 taste:border-t taste:border-border taste:pt-4 taste:sm:flex-row">
                    <div className="taste:text-xs taste:text-muted-foreground">
                        Showing {designs.from ?? 0}–{designs.to ?? 0} of {designs.total.toLocaleString()}
                    </div>
                    <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-1.5">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={!designs.prev_page_url}
                            onClick={() => designs.prev_page_url && router.visit(designs.prev_page_url)}
                        >
                            Previous
                        </Button>
                        <span className="taste:px-2 taste:text-xs taste:text-muted-foreground taste:tabular-nums">
                            Page {designs.current_page} / {designs.last_page}
                        </span>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={!designs.next_page_url}
                            onClick={() => designs.next_page_url && router.visit(designs.next_page_url)}
                        >
                            Next
                        </Button>
                    </div>
                </div>
            ) : null}
        </div>
    );
}
