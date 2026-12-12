import { router } from '@inertiajs/react';
import { type CSSProperties, useState } from 'react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Badge,
    Button,
    Card,
    CardContent,
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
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
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

type CallRow = {
    id: string;
    task: string;
    scope: string;
    tier: string;
    provider: string;
    model: string;
    attempt: number;
    success: boolean;
    status_code: number | null;
    error_class: string | null;
    error_message: string | null;
    input_tokens: number;
    output_tokens: number;
    cost_usd: number | null;
    latency_ms: number;
    project_id: string | null;
    uncalibrated: boolean;
    created_at: string;
};

type CallDetail = CallRow & {
    cached_tokens: number | null;
    related_type: string | null;
    related_id: string | null;
    prompt_body: string | null;
    response_body: string | null;
    meta: Record<string, unknown> | null;
};

type Filters = {
    task?: string;
    tier?: string;
    model?: string;
    provider?: string;
    status?: string;
    search?: string;
    from?: string;
    to?: string;
};

type Props = {
    title: string;
    description: string;
    filters: Filters;
    calls: {
        data: CallRow[];
        current_page: number;
        last_page: number;
        total: number;
    };
    options: {
        tasks: string[];
        tiers: string[];
        models: string[];
        providers: string[];
    };
    storePrompts: boolean;
    retentionDays: number;
};

const ALL = '__all';

function formatUsd(cost: number | null): string {
    if (cost === null) return '—';
    if (cost > 0 && cost < 0.01) return `$${cost.toFixed(5)}`;

    return `$${cost.toFixed(4)}`;
}

export default function AiCalls({
    title,
    description,
    filters,
    calls,
    options,
    storePrompts,
    retentionDays,
}: Props) {
    useBreadcrumbs([{ label: 'AI', href: adminUrl('taste/ai/usage') }, { label: 'Call log' }]);

    const [detail, setDetail] = useState<CallDetail | null>(null);

    const visit = (changes: Partial<Filters> & { page?: number }) => {
        const next = Object.fromEntries(
            Object.entries({ ...filters, ...changes }).filter(
                ([, value]) => value !== undefined && value !== '' && value !== ALL,
            ),
        );

        router.get(adminUrl('taste/ai/calls'), next, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const openDetail = async (id: string) => {
        const response = await fetch(adminUrl(`taste/ai/calls/${id}`), {
            headers: { Accept: 'application/json' },
        });
        if (response.ok) {
            setDetail((await response.json()) as CallDetail);
        }
    };

    const subtitle = storePrompts
        ? `${description} Prompt bodies are stored and pruned after ${retentionDays} days.`
        : `${description} Prompt body storage is currently off.`;

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <PageHeader
                title={title}
                description={subtitle}
                menu={[
                    { label: 'AI usage', href: adminUrl('taste/ai/usage') },
                    { label: 'Taste Lab settings', href: adminUrl('settings/taste') },
                ]}
            />

            <Card>
                <CardContent className="taste:pt-6">
                    <div className="taste:mb-4 taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                        <SearchInput
                            value={filters.search}
                            onSearch={(search) => visit({ search, page: 1 })}
                            placeholder="Search task, model, error, project..."
                            className="taste:w-64"
                        />
                        <FilterSelect
                            label="Task"
                            value={filters.task}
                            onChange={(task) => visit({ task, page: 1 })}
                            options={options.tasks.map((v) => ({ value: v, label: v }))}
                        />
                        <FilterSelect
                            label="Tier"
                            value={filters.tier}
                            onChange={(tier) => visit({ tier, page: 1 })}
                            options={options.tiers.map((v) => ({ value: v, label: v }))}
                        />
                        <FilterSelect
                            label="Model"
                            value={filters.model}
                            onChange={(model) => visit({ model, page: 1 })}
                            options={options.models.map((v) => ({ value: v, label: v }))}
                        />
                        <FilterSelect
                            label="Status"
                            value={filters.status}
                            onChange={(status) => visit({ status, page: 1 })}
                            options={[
                                { value: 'success', label: 'Succeeded' },
                                { value: 'failed', label: 'Failed' },
                                { value: 'uncalibrated', label: 'Uncalibrated' },
                            ]}
                        />
                        <input
                            type="date"
                            aria-label="From date"
                            value={filters.from ?? ''}
                            onChange={(e) => visit({ from: e.target.value, page: 1 })}
                            className="taste:h-9 taste:rounded-md taste:border taste:border-input taste:bg-background taste:px-2 taste:text-sm"
                        />
                        <input
                            type="date"
                            aria-label="To date"
                            value={filters.to ?? ''}
                            onChange={(e) => visit({ to: e.target.value, page: 1 })}
                            className="taste:h-9 taste:rounded-md taste:border taste:border-input taste:bg-background taste:px-2 taste:text-sm"
                        />
                        <span className="taste:ml-auto taste:text-sm taste:text-muted-foreground">
                            {calls.total} call{calls.total === 1 ? '' : 's'}
                        </span>
                    </div>

                    <div className="taste:w-full taste:overflow-x-auto">
                        <Table className="taste:w-full taste:min-w-[880px]">
                            <TableHeader>
                                <TableRow>
                                    <TableHead>When</TableHead>
                                    <TableHead>Task / Tier</TableHead>
                                    <TableHead>Model / Provider</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead className="taste:text-right">Tokens</TableHead>
                                    <TableHead className="taste:text-right">Cost</TableHead>
                                    <TableHead className="taste:text-right">Latency</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {calls.data.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={7}
                                            className="taste:py-10 taste:text-center taste:text-muted-foreground"
                                        >
                                            No AI calls logged yet.
                                        </TableCell>
                                    </TableRow>
                                )}
                                {calls.data.map((row, index) => {
                                    const dt = new Date(row.created_at);

                                    return (
                                        <TableRow
                                            key={row.id}
                                            className="sunrice-row-in taste:cursor-pointer"
                                            style={{ '--i': index } as CSSProperties}
                                            onClick={() => openDetail(row.id)}
                                        >
                                            <TableCell className="taste:text-xs taste:text-muted-foreground taste:whitespace-nowrap">
                                                <div>{dt.toLocaleDateString()}</div>
                                                <div>{dt.toLocaleTimeString()}</div>
                                            </TableCell>
                                            <TableCell>
                                                <div className="taste:font-medium">{row.task}</div>
                                                <div className="taste:text-xs taste:text-muted-foreground">
                                                    {row.tier} · {row.scope}
                                                </div>
                                            </TableCell>
                                            <TableCell className="taste:min-w-0">
                                                <div className="taste:truncate taste:text-xs taste:font-medium" title={row.model}>
                                                    {row.model}
                                                </div>
                                                <div className="taste:text-xs taste:text-muted-foreground">
                                                    {row.provider}
                                                    {row.attempt > 1 ? ` · attempt #${row.attempt}` : ''}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-1">
                                                    <Badge variant={row.success ? 'secondary' : 'destructive'}>
                                                        {row.success ? 'OK' : 'Failed'}
                                                    </Badge>
                                                    {row.uncalibrated && (
                                                        <Badge variant="outline">Uncalibrated</Badge>
                                                    )}
                                                </div>
                                                {row.error_message && (
                                                    <div
                                                        className="taste:mt-1 taste:max-w-xs taste:truncate taste:text-xs taste:text-destructive"
                                                        title={row.error_message}
                                                    >
                                                        {row.error_message}
                                                    </div>
                                                )}
                                            </TableCell>
                                            <TableCell className="taste:text-right taste:tabular-nums taste:whitespace-nowrap">
                                                {row.input_tokens} / {row.output_tokens}
                                            </TableCell>
                                            <TableCell className="taste:text-right taste:tabular-nums taste:whitespace-nowrap">
                                                {formatUsd(row.cost_usd)}
                                            </TableCell>
                                            <TableCell className="taste:text-right taste:tabular-nums taste:whitespace-nowrap taste:text-muted-foreground">
                                                {row.latency_ms} ms
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>

                    {calls.last_page > 1 && (
                        <div className="taste:mt-4 taste:flex taste:items-center taste:justify-end taste:gap-2 taste:text-sm">
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={calls.current_page <= 1}
                                onClick={() => visit({ page: calls.current_page - 1 })}
                            >
                                Previous
                            </Button>
                            <span>
                                Page {calls.current_page} of {calls.last_page}
                            </span>
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={calls.current_page >= calls.last_page}
                                onClick={() => visit({ page: calls.current_page + 1 })}
                            >
                                Next
                            </Button>
                        </div>
                    )}
                </CardContent>
            </Card>

            <Dialog open={detail !== null} onOpenChange={(open: boolean) => !open && setDetail(null)}>
                <DialogContent className="taste:max-h-[85vh] taste:max-w-3xl taste:overflow-y-auto">
                    {detail && <DetailDialog detail={detail} />}
                </DialogContent>
            </Dialog>
        </div>
    );
}

function FilterSelect({
    label,
    value,
    onChange,
    options,
}: {
    label: string;
    value?: string;
    onChange: (value: string | undefined) => void;
    options: { value: string; label: string }[];
}) {
    return (
        <Select value={value ?? ALL} onValueChange={(next: string) => onChange(next === ALL ? undefined : next)}>
            <SelectTrigger className="taste:w-40" aria-label={label}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={ALL}>Any {label.toLowerCase()}</SelectItem>
                {options.map((opt) => (
                    <SelectItem key={opt.value} value={opt.value}>
                        {opt.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

function DetailDialog({ detail }: { detail: CallDetail }) {
    const facts: [string, string][] = [
        ['ID', detail.id],
        ['When', new Date(detail.created_at).toLocaleString()],
        ['Task / Scope', `${detail.task} (${detail.scope})`],
        ['Tier', detail.tier],
        ['Provider / Model', `${detail.provider} · ${detail.model}`],
        ['Attempt', `#${detail.attempt}`],
        ['Status', detail.success ? `OK (${detail.status_code ?? 200})` : `Failed (${detail.status_code ?? 'error'})`],
        ['Uncalibrated', detail.uncalibrated ? 'Yes (cheap tier fallback)' : 'No'],
        ['Tokens (in / out / cached)', `${detail.input_tokens} / ${detail.output_tokens} / ${detail.cached_tokens ?? 0}`],
        ['Cost', formatUsd(detail.cost_usd)],
        ['Latency', `${detail.latency_ms} ms`],
        ['Project ID', detail.project_id ?? '—'],
        ['Related', detail.related_type ? `${detail.related_type} (${detail.related_id ?? '—'})` : '—'],
    ];

    return (
        <>
            <DialogHeader>
                <DialogTitle>AI call {detail.id}</DialogTitle>
                <DialogDescription>
                    {detail.task} on {detail.model}
                </DialogDescription>
            </DialogHeader>
            <dl className="taste:grid taste:grid-cols-[11rem_1fr] taste:gap-x-4 taste:gap-y-1 taste:text-sm">
                {facts.map(([label, val]) => (
                    <div key={label} className="taste:contents">
                        <dt className="taste:text-muted-foreground">{label}</dt>
                        <dd className="taste:break-all">{val}</dd>
                    </div>
                ))}
            </dl>
            {detail.error_message && (
                <DetailBlock
                    title={detail.error_class ? `Error (${detail.error_class})` : 'Error'}
                    text={detail.error_message}
                    destructive
                />
            )}
            {detail.prompt_body && <DetailBlock title="Prompt body" text={detail.prompt_body} />}
            {detail.response_body && <DetailBlock title="Response body" text={detail.response_body} />}
            {detail.meta && (
                <DetailBlock title="Metadata" text={JSON.stringify(detail.meta, null, 2)} />
            )}
        </>
    );
}

function DetailBlock({
    title,
    text,
    destructive = false,
}: {
    title: string;
    text: string;
    destructive?: boolean;
}) {
    return (
        <div>
            <div className="taste:mb-1 taste:text-sm taste:font-medium">{title}</div>
            <pre
                className={`taste:max-h-64 taste:overflow-auto taste:rounded-md taste:bg-muted/60 taste:p-3 taste:text-xs taste:whitespace-pre-wrap taste:break-words ${
                    destructive ? 'taste:text-destructive' : ''
                }`}
            >
                {text}
            </pre>
        </div>
    );
}
