import { type CSSProperties } from 'react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Card,
    CardContent,
    CardHeader,
    CardTitle,
    PageHeader,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
    useBreadcrumbs,
} from '@imajiner/admin-sdk/ui';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

type BreakdownRow = {
    name: string;
    calls: number;
    failed: number;
    cost_usd: number;
    input_tokens: number;
    output_tokens: number;
};

type DayRow = {
    date: string;
    calls: number;
    failed: number;
    cost_usd: number;
    tokens: number;
};

type BudgetsSummary = {
    global_daily: { spent_usd: number; cap_usd: number | null };
    curation_monthly: { spent_usd: number; cap_usd: number | null };
    project_create_cap_usd: number | null;
};

type MonthSummary = {
    calls: number;
    failed: number;
    uncalibrated: number;
    cost_usd: number;
    input_tokens: number;
    output_tokens: number;
};

type Props = {
    title: string;
    description: string;
    month: string;
    budgets: BudgetsSummary;
    monthSummary: MonthSummary;
    days: DayRow[];
    byTask: BreakdownRow[];
    byTier: BreakdownRow[];
    byModel: BreakdownRow[];
    byProject: BreakdownRow[];
};

function usd(amount: number): string {
    if (amount > 0 && amount < 0.01) {
        return `$${amount.toFixed(4)}`;
    }

    return `$${amount.toFixed(2)}`;
}

function compact(n: number): string {
    if (n >= 1_000_000) return `${(n / 1_000_000).toFixed(1)}M`;
    if (n >= 1_000) return `${(n / 1_000).toFixed(1)}k`;

    return String(n);
}

export default function AiUsage({
    title,
    description,
    month,
    budgets,
    monthSummary,
    days,
    byTask,
    byTier,
    byModel,
    byProject,
}: Props) {
    useBreadcrumbs([{ label: 'AI', href: adminUrl('taste/ai/usage') }, { label: 'Usage' }]);

    const peakCost = Math.max(...days.map((d) => d.cost_usd), 0.0001);
    const hasAnySpend = days.some((d) => d.cost_usd > 0);
    const peakMetric = hasAnySpend
        ? peakCost
        : Math.max(...days.map((d) => d.calls), 1);

    const dailyRatio =
        budgets.global_daily.cap_usd !== null && budgets.global_daily.cap_usd > 0
            ? budgets.global_daily.spent_usd / budgets.global_daily.cap_usd
            : null;
    const curationRatio =
        budgets.curation_monthly.cap_usd !== null && budgets.curation_monthly.cap_usd > 0
            ? budgets.curation_monthly.spent_usd / budgets.curation_monthly.cap_usd
            : null;

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <PageHeader
                title={title}
                description={description}
                menu={[
                    { label: 'AI call log', href: adminUrl('taste/ai/calls') },
                    { label: 'Taste Lab settings', href: adminUrl('settings/taste') },
                ]}
            />

            <div className="taste:grid taste:gap-4 sm:taste:grid-cols-3">
                <BudgetMeter
                    label="Global spend today"
                    value={usd(budgets.global_daily.spent_usd)}
                    share={dailyRatio}
                    caption={
                        budgets.global_daily.cap_usd !== null
                            ? `of ${usd(budgets.global_daily.cap_usd)} daily cap`
                            : 'no daily cap'
                    }
                />
                <BudgetMeter
                    label={`Curation in ${month}`}
                    value={usd(budgets.curation_monthly.spent_usd)}
                    share={curationRatio}
                    caption={
                        budgets.curation_monthly.cap_usd !== null
                            ? `of ${usd(budgets.curation_monthly.cap_usd)} monthly cap`
                            : 'no monthly curation cap'
                    }
                />
                <BudgetMeter
                    label={`Total in ${month}`}
                    value={usd(monthSummary.cost_usd)}
                    share={null}
                    caption={`${monthSummary.calls} calls · ${monthSummary.failed} failed · ${monthSummary.uncalibrated} uncalibrated`}
                />
            </div>

            <Card>
                <CardHeader>
                    <CardTitle>Last 30 days ({hasAnySpend ? 'spend USD' : 'calls'})</CardTitle>
                </CardHeader>
                <CardContent>
                    <div
                        className="taste:flex taste:h-40 taste:items-end taste:gap-1"
                        role="img"
                        aria-label="Daily AI spend over the last 30 days"
                    >
                        {days.map((d, index) => {
                            const metric = hasAnySpend ? d.cost_usd : d.calls;
                            const pct = Math.max(metric > 0 ? 4 : 1, (metric / peakMetric) * 100);

                            return (
                                <div
                                    key={d.date}
                                    className="taste:group taste:relative taste:flex taste:h-full taste:flex-1 taste:items-end"
                                >
                                    <div
                                        className="sunrice-row-in taste:w-full taste:rounded-t-sm taste:bg-primary/70 taste:transition-colors taste:group-hover:bg-primary"
                                        style={{ height: `${pct}%`, '--i': index } as CSSProperties}
                                    />
                                    <div className="taste:pointer-events-none taste:absolute taste:bottom-full taste:left-1/2 taste:z-10 taste:mb-1 taste:hidden taste:-translate-x-1/2 taste:whitespace-nowrap taste:rounded-md taste:bg-popover taste:px-2 taste:py-1 taste:text-xs taste:shadow-pop taste:group-hover:block">
                                        {new Date(`${d.date}T00:00:00`).toLocaleDateString(undefined, {
                                            day: 'numeric',
                                            month: 'short',
                                        })}
                                        : {usd(d.cost_usd)} · {d.calls} calls · {compact(d.tokens)} tokens
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                    <div className="taste:mt-1 taste:flex taste:justify-between taste:text-xs taste:text-muted-foreground">
                        <span>
                            {days[0] &&
                                new Date(`${days[0].date}T00:00:00`).toLocaleDateString(undefined, {
                                    day: 'numeric',
                                    month: 'short',
                                })}
                        </span>
                        <span>Today</span>
                    </div>
                </CardContent>
            </Card>

            <div className="taste:grid taste:gap-4 lg:taste:grid-cols-2">
                <BreakdownTable title={`By task (${month})`} rows={byTask} />
                <BreakdownTable title={`By tier (${month})`} rows={byTier} />
            </div>

            <div className="taste:grid taste:gap-4 lg:taste:grid-cols-2">
                <BreakdownTable title={`By model (${month})`} rows={byModel} />
                <BreakdownTable
                    title={
                        budgets.project_create_cap_usd !== null
                            ? `Create spend by project (cap ${usd(budgets.project_create_cap_usd)})`
                            : 'Create spend by project'
                    }
                    rows={byProject}
                    emptyText="No project Create spend recorded yet."
                />
            </div>
        </div>
    );
}

function BudgetMeter({
    label,
    value,
    share,
    caption,
}: {
    label: string;
    value: string;
    share: number | null;
    caption: string;
}) {
    const clamped = share === null ? null : Math.min(1, share);

    return (
        <Card>
            <CardContent className="taste:pt-5">
                <div className="taste:text-sm taste:text-muted-foreground">{label}</div>
                <div className="sunrice-page-title taste:mt-1 taste:text-2xl taste:tabular-nums">{value}</div>
                {clamped !== null && (
                    <div className="taste:mt-2 taste:h-1.5 taste:overflow-hidden taste:rounded-full taste:bg-muted">
                        <div
                            className={`taste:h-full taste:rounded-full ${
                                clamped >= 0.9
                                    ? 'taste:bg-destructive'
                                    : clamped >= 0.7
                                      ? 'taste:bg-amber-500'
                                      : 'taste:bg-primary'
                            }`}
                            style={{ width: `${clamped * 100}%` }}
                        />
                    </div>
                )}
                <div className="taste:mt-1.5 taste:text-xs taste:text-muted-foreground">{caption}</div>
            </CardContent>
        </Card>
    );
}

function BreakdownTable({
    title,
    rows,
    emptyText = 'Nothing logged yet this month.',
}: {
    title: string;
    rows: BreakdownRow[];
    emptyText?: string;
}) {
    const maxCost = Math.max(...rows.map((r) => r.cost_usd), 0.0001);

    return (
        <Card>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
            </CardHeader>
            <CardContent>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Name</TableHead>
                            <TableHead className="taste:text-right">Calls</TableHead>
                            <TableHead className="taste:text-right">Tokens in / out</TableHead>
                            <TableHead className="taste:text-right">Spend</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.length === 0 && (
                            <TableRow>
                                <TableCell colSpan={4} className="taste:py-6 taste:text-center taste:text-muted-foreground">
                                    {emptyText}
                                </TableCell>
                            </TableRow>
                        )}
                        {rows.map((r) => {
                            const barWidth = r.cost_usd > 0 ? Math.max(4, (r.cost_usd / maxCost) * 100) : 0;

                            return (
                                <TableRow key={r.name}>
                                    <TableCell className="taste:min-w-0">
                                        <div className="taste:break-all taste:font-medium">{r.name}</div>
                                        {barWidth > 0 && (
                                            <div className="taste:mt-1 taste:h-1 taste:w-full taste:overflow-hidden taste:rounded-full taste:bg-muted">
                                                <div
                                                    className="taste:h-full taste:rounded-full taste:bg-primary/60"
                                                    style={{ width: `${barWidth}%` }}
                                                />
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell className="taste:text-right taste:tabular-nums">
                                        {r.calls}
                                        {r.failed > 0 && (
                                            <span className="taste:ml-1 taste:text-xs taste:text-destructive">
                                                ({r.failed} err)
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell className="taste:text-right taste:tabular-nums taste:whitespace-nowrap">
                                        {compact(r.input_tokens)} / {compact(r.output_tokens)}
                                    </TableCell>
                                    <TableCell className="taste:text-right taste:tabular-nums taste:whitespace-nowrap">
                                        {usd(r.cost_usd)}
                                    </TableCell>
                                </TableRow>
                            );
                        })}
                    </TableBody>
                </Table>
            </CardContent>
        </Card>
    );
}
