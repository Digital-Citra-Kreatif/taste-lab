import { Button, Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import { ArrowRight, RefreshCw, Undo2 } from 'lucide-react';
import type { SwipeConfidenceInfo, SwipeSummary } from '@/types/swipe.ts';

interface RoundBreakViewProps {
    summary: SwipeSummary | null;
    loadingSummary: boolean;
    confidence: SwipeConfidenceInfo;
    pendingSyncCount: number;
    failedSyncCount: number;
    syncError: string | null;
    advancing: boolean;
    canFinish: boolean;
    canUndo: boolean;
    onContinue: () => void;
    onRetrySync: () => void;
    onUndo: () => void;
    onFinish: () => void;
}

const CHIP_TONE: Record<string, string> = {
    like: 'taste:border-emerald-600/30 taste:bg-emerald-50/70 taste:text-emerald-950 dark:taste:bg-emerald-950/40 dark:taste:text-emerald-100',
    dislike: 'taste:border-rose-600/30 taste:bg-rose-50/70 taste:text-rose-950 dark:taste:bg-rose-950/40 dark:taste:text-rose-100',
    unclear: 'taste:border-amber-600/30 taste:bg-amber-50/70 taste:text-amber-950 dark:taste:bg-amber-950/40 dark:taste:text-amber-100',
    note: 'taste:border-border taste:bg-muted/50 taste:text-foreground',
};

export function RoundBreakView({
    summary,
    loadingSummary,
    confidence,
    pendingSyncCount,
    failedSyncCount,
    syncError,
    advancing,
    canFinish,
    canUndo,
    onContinue,
    onRetrySync,
    onUndo,
    onFinish,
}: RoundBreakViewProps) {
    const blockedBySync = pendingSyncCount > 0 || failedSyncCount > 0;

    return (
        <div
            className="taste:flex taste:flex-1 taste:items-center taste:justify-center taste:py-4"
            data-testid="round-break"
        >
            <Card className="taste:w-full taste:max-w-lg taste:shadow-card">
                <CardHeader>
                    <CardDescription>
                        Round {(summary?.round ?? 0) + 1} complete · {confidence.percent}% model confidence
                    </CardDescription>
                    <CardTitle className="taste:text-xl">
                        {summary?.headline ?? "Here's what we're seeing so far"}
                    </CardTitle>
                </CardHeader>

                <CardContent className="taste:flex taste:flex-col taste:gap-5">
                    {loadingSummary && !summary ? (
                        <div className="taste:flex taste:flex-col taste:gap-2">
                            <div className="taste:h-10 taste:w-full taste:rounded-lg taste:bg-muted sunrice-shimmer" />
                            <div className="taste:h-10 taste:w-4/5 taste:rounded-lg taste:bg-muted sunrice-shimmer" />
                            <div className="taste:h-10 taste:w-3/4 taste:rounded-lg taste:bg-muted sunrice-shimmer" />
                        </div>
                    ) : (
                        <ul className="taste:flex taste:flex-col taste:gap-2.5" aria-label="Round insights">
                            {(summary?.chips ?? []).map((chip, index) => (
                                <li
                                    key={`${chip.kind}-${index}`}
                                    className={`taste:flex taste:flex-col taste:gap-0.5 taste:rounded-lg taste:border taste:px-3.5 taste:py-2.5 ${
                                        CHIP_TONE[chip.kind] ?? CHIP_TONE.note
                                    }`}
                                >
                                    <span className="taste:text-sm taste:font-medium">{chip.label}</span>
                                    {chip.detail && (
                                        <span className="taste:text-xs taste:opacity-75">{chip.detail}</span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}

                    {blockedBySync && (
                        <div
                            className="taste:flex taste:flex-col taste:gap-2 taste:rounded-lg taste:border taste:border-destructive/40 taste:bg-destructive/5 taste:p-3 taste:text-xs"
                            role="alert"
                            data-testid="round-sync-blocker"
                        >
                            <p className="taste:font-medium taste:text-foreground">
                                {failedSyncCount > 0
                                    ? `${failedSyncCount} swipe${failedSyncCount === 1 ? '' : 's'} failed to sync. Sync before starting the next round.`
                                    : `Syncing ${pendingSyncCount} swipe${pendingSyncCount === 1 ? '' : 's'} before the next round…`}
                            </p>
                            {syncError && <p className="taste:text-destructive">{syncError}</p>}
                            {failedSyncCount > 0 && (
                                <div>
                                    <Button type="button" variant="outline" size="sm" onClick={onRetrySync}>
                                        <RefreshCw className="taste:size-3.5" />
                                        Retry sync
                                    </Button>
                                </div>
                            )}
                        </div>
                    )}

                    <div className="taste:flex taste:flex-col taste:gap-2 taste:sm:flex-row taste:sm:items-center taste:sm:justify-between">
                        <div className="taste:flex taste:items-center taste:gap-2">
                            {canUndo && (
                                <Button type="button" variant="outline" size="sm" onClick={onUndo}>
                                    <Undo2 className="taste:size-3.5" />
                                    Undo last
                                </Button>
                            )}
                            {canFinish && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={blockedBySync}
                                    onClick={onFinish}
                                >
                                    I&apos;m done
                                </Button>
                            )}
                        </div>

                        <Button
                            type="button"
                            disabled={advancing || blockedBySync}
                            onClick={onContinue}
                            className="taste:w-full taste:sm:w-auto"
                            data-testid="continue-round-button"
                        >
                            {advancing ? 'Loading next round…' : 'Continue'}
                            <ArrowRight className="taste:size-4" />
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}
