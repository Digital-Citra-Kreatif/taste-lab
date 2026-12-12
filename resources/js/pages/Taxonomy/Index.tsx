import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Badge,
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
    PageHeader,
    SearchInput,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import type { TaxonomyScale } from '@/lib/libraryTypes.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

interface TaxonomyRow {
    id: string;
    key: string;
    version: number;
    group: string;
    kind: 'choice' | 'score' | 'tag' | 'measured';
    label: string;
    options: Record<string, string> | null;
    scale: TaxonomyScale | null;
    jev_instructions: string | null;
    jev_criteria: Record<string, string> | null;
    in_preference_model: boolean;
    core: boolean;
    sort: number;
}

interface TaxonomyPageProps {
    currentVersion: number;
    activeVersion: number;
    availableVersions: number[];
    attributes: TaxonomyRow[];
}

export default function TaxonomyIndex({
    currentVersion,
    activeVersion,
    availableVersions,
    attributes,
}: TaxonomyPageProps) {
    useBreadcrumbs([{ label: 'Taxonomy' }]);

    const [search, setSearch] = useState<string>('');
    const [kindFilter, setKindFilter] = useState<string>('all');

    const filtered = useMemo(() => {
        const needle = search.trim().toLowerCase();
        return attributes.filter((attr) => {
            if (kindFilter !== 'all' && attr.kind !== kindFilter) {
                return false;
            }
            if (!needle) {
                return true;
            }
            return (
                attr.key.toLowerCase().includes(needle) ||
                attr.label.toLowerCase().includes(needle) ||
                attr.group.toLowerCase().includes(needle)
            );
        });
    }, [attributes, kindFilter, search]);

    const grouped = useMemo(() => {
        const map = new Map<string, TaxonomyRow[]>();
        for (const attr of filtered) {
            const list = map.get(attr.group) ?? [];
            list.push(attr);
            map.set(attr.group, list);
        }
        return Array.from(map.entries());
    }, [filtered]);

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <PageHeader
                title="Taxonomy"
                description={`Version ${activeVersion} · ${attributes.length} attributes defining tagging, measurement, and preference features.`}
                actions={
                    availableVersions.length > 1 ? (
                        <Select
                            value={String(activeVersion)}
                            onValueChange={(v: string) =>
                                router.get(adminUrl('taste/taxonomy'), { version: v }, { preserveScroll: true })
                            }
                        >
                            <SelectTrigger className="taste:w-[140px]">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {availableVersions.map((ver) => (
                                    <SelectItem key={ver} value={String(ver)}>
                                        Version {ver} {ver === currentVersion ? '(current)' : ''}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    ) : undefined
                }
            >
                <Badge variant="outline">v{activeVersion}</Badge>
            </PageHeader>

            <div className="taste:rounded-lg taste:border taste:border-border taste:bg-muted/40 taste:px-4 taste:py-3 taste:text-sm taste:text-muted-foreground">
                <strong className="taste:text-foreground">Read-only view:</strong> Editing taxonomy options or adding
                attributes and triggering library-wide re-tagging will be enabled when the Curator pipeline (W6) lands.
            </div>

            <div className="taste:flex taste:flex-col taste:gap-2 taste:sm:flex-row taste:sm:items-center">
                <div className="taste:flex-1">
                    <SearchInput
                        value={search}
                        onSearch={setSearch}
                        placeholder="Filter attributes by key, label, or group..."
                        aria-label="Filter taxonomy attributes"
                    />
                </div>
                <Select value={kindFilter} onValueChange={setKindFilter}>
                    <SelectTrigger className="taste:w-full taste:sm:w-[160px]">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">All kinds</SelectItem>
                        <SelectItem value="choice">Choice</SelectItem>
                        <SelectItem value="score">Score</SelectItem>
                        <SelectItem value="tag">Tag</SelectItem>
                        <SelectItem value="measured">Measured</SelectItem>
                    </SelectContent>
                </Select>
            </div>

            {grouped.length === 0 ? (
                <Card>
                    <CardContent className="taste:py-10 taste:text-center taste:text-sm taste:text-muted-foreground">
                        No attributes match the current filter.
                    </CardContent>
                </Card>
            ) : (
                grouped.map(([groupName, rows]) => (
                    <Card key={groupName}>
                        <CardHeader>
                            <CardTitle>{groupName}</CardTitle>
                            <CardDescription>
                                {rows.length} attribute{rows.length === 1 ? '' : 's'}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="taste:flex taste:flex-col taste:divide-y taste:divide-border">
                            {rows.map((attr) => (
                                <div key={attr.id} className="taste:flex taste:flex-col taste:gap-2.5 taste:py-4 taste:first:pt-0 taste:last:pb-0">
                                    <div className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-2">
                                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                            <span className="taste:text-sm taste:font-semibold">{attr.label}</span>
                                            <code className="taste:rounded taste:bg-muted taste:px-1.5 taste:py-0.5 taste:font-mono taste:text-xs">
                                                {attr.key}
                                            </code>
                                        </div>
                                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-1.5">
                                            <Badge variant="outline">{attr.kind}</Badge>
                                            {attr.core ? <Badge variant="default">core</Badge> : null}
                                            {!attr.in_preference_model ? (
                                                <Badge variant="secondary">filter-only</Badge>
                                            ) : null}
                                        </div>
                                    </div>

                                    {attr.jev_instructions ? (
                                        <p className="taste:text-xs taste:leading-relaxed taste:text-muted-foreground">
                                            {attr.jev_instructions}
                                        </p>
                                    ) : null}

                                    {attr.options ? (
                                        <div className="taste:flex taste:flex-wrap taste:gap-1.5">
                                            {Object.entries(attr.options).map(([optKey, optLabel]) => (
                                                <Badge key={optKey} variant="secondary" className="taste:font-normal">
                                                    {optLabel} <span className="taste:opacity-60">({optKey})</span>
                                                </Badge>
                                            ))}
                                        </div>
                                    ) : null}

                                    {attr.scale ? (
                                        <div className="taste:text-xs taste:text-muted-foreground">
                                            Scale:{' '}
                                            {attr.scale.min !== undefined && attr.scale.max !== undefined
                                                ? `${attr.scale.min}..${attr.scale.max}`
                                                : ''}
                                            {attr.scale.min_label && attr.scale.max_label
                                                ? ` (${attr.scale.min_label} → ${attr.scale.max_label})`
                                                : ''}
                                            {attr.scale.unit ? ` · unit: ${attr.scale.unit}` : ''}
                                            {attr.scale.description ? ` — ${attr.scale.description}` : ''}
                                        </div>
                                    ) : null}

                                    {attr.jev_criteria && Object.keys(attr.jev_criteria).length > 0 ? (
                                        <details className="taste:rounded-md taste:border taste:border-border taste:bg-muted/20 taste:px-3 taste:py-2">
                                            <summary className="taste:cursor-pointer taste:text-xs taste:font-medium taste:text-foreground">
                                                Decisions criteria ({Object.keys(attr.jev_criteria).length})
                                            </summary>
                                            <dl className="taste:mt-2 taste:flex taste:flex-col taste:gap-1.5 taste:text-xs">
                                                {Object.entries(attr.jev_criteria).map(([k, desc]) => (
                                                    <div key={k} className="taste:flex taste:flex-col taste:gap-0.5 taste:sm:flex-row taste:sm:gap-2">
                                                        <dt className="taste:w-36 taste:shrink-0 taste:font-mono taste:font-medium taste:text-foreground">
                                                            {k}
                                                        </dt>
                                                        <dd className="taste:text-muted-foreground">{desc}</dd>
                                                    </div>
                                                ))}
                                            </dl>
                                        </details>
                                    ) : null}
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                ))
            )}
        </div>
    );
}
