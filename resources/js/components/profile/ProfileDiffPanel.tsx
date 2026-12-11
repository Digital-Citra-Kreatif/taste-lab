import { Badge, Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import type { ProfileDiff } from '@/types/profile.ts';

export function ProfileDiffPanel({ diff }: { diff: ProfileDiff }) {
    return (
        <Card className="taste:border-primary/40">
            <CardHeader>
                <div className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-2">
                    <div>
                        <CardTitle className="taste:text-base">
                            Diff: v{diff.candidate_version} vs confirmed v{diff.baseline_version}
                        </CardTitle>
                        <CardDescription>
                            Changes accumulated since confirmed profile v{diff.baseline_version}.
                        </CardDescription>
                    </div>
                    <Badge variant={diff.has_changes ? 'warning' : 'secondary'}>
                        {diff.has_changes ? 'Modified' : 'Identical'}
                    </Badge>
                </div>
            </CardHeader>
            <CardContent className="taste:flex taste:flex-col taste:gap-4">
                {!diff.has_changes ? (
                    <p className="taste:text-sm taste:text-muted-foreground">
                        No changes yet compared to confirmed v{diff.baseline_version}.
                    </p>
                ) : (
                    <>
                        {diff.traits.length > 0 && (
                            <div className="taste:flex taste:flex-col taste:gap-2">
                                <h3 className="taste:text-xs taste:font-semibold taste:uppercase taste:tracking-wide taste:text-muted-foreground">
                                    Trait changes ({diff.traits.length})
                                </h3>
                                <ul className="taste:flex taste:flex-col taste:gap-1.5">
                                    {diff.traits.map((change) => (
                                        <li
                                            key={change.key}
                                            className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-2 taste:rounded taste:border taste:border-border taste:px-3 taste:py-1.5 taste:text-sm"
                                        >
                                            <span className="taste:font-medium taste:text-foreground">
                                                {change.attribute_label}
                                                {change.value ? `: ${change.value}` : ''}
                                            </span>
                                            <span className="taste:text-xs taste:text-muted-foreground">
                                                {change.kind === 'added' && `Added to ${change.after_column}`}
                                                {change.kind === 'removed' && `Removed from ${change.before_column}`}
                                                {change.kind === 'moved' &&
                                                    `Moved ${change.before_column} → ${change.after_column}`}
                                                {change.kind === 'strength_changed' &&
                                                    `Strength ${Math.round((change.before_strength ?? 0) * 100)}% → ${Math.round((change.after_strength ?? 0) * 100)}%`}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {(diff.moodboard.pinned_added.length > 0 ||
                            diff.moodboard.pinned_removed.length > 0 ||
                            diff.moodboard.excluded_added.length > 0 ||
                            diff.moodboard.excluded_removed.length > 0) && (
                            <div className="taste:flex taste:flex-col taste:gap-1.5">
                                <h3 className="taste:text-xs taste:font-semibold taste:uppercase taste:tracking-wide taste:text-muted-foreground">
                                    Moodboard changes
                                </h3>
                                <div className="taste:flex taste:flex-wrap taste:gap-2 taste:text-xs">
                                    {diff.moodboard.pinned_added.map((d) => (
                                        <Badge key={`pa-${d.id}`} variant="success">
                                            + Pinned: {d.label}
                                        </Badge>
                                    ))}
                                    {diff.moodboard.pinned_removed.map((d) => (
                                        <Badge key={`pr-${d.id}`} variant="outline">
                                            − Unpinned: {d.label}
                                        </Badge>
                                    ))}
                                    {diff.moodboard.excluded_added.map((d) => (
                                        <Badge key={`ea-${d.id}`} variant="warning">
                                            + Excluded: {d.label}
                                        </Badge>
                                    ))}
                                    {diff.moodboard.excluded_removed.map((d) => (
                                        <Badge key={`er-${d.id}`} variant="outline">
                                            − Restored: {d.label}
                                        </Badge>
                                    ))}
                                </div>
                            </div>
                        )}

                        {diff.narrative.changed && (
                            <div className="taste:flex taste:flex-col taste:gap-2">
                                <h3 className="taste:text-xs taste:font-semibold taste:uppercase taste:tracking-wide taste:text-muted-foreground">
                                    Narrative diff
                                </h3>
                                <div className="taste:max-h-56 taste:overflow-y-auto taste:rounded-md taste:border taste:border-border taste:bg-muted/20 taste:p-2.5 taste:font-mono taste:text-xs">
                                    {diff.narrative.lines.map((line, index) => (
                                        <div
                                            key={index}
                                            className={`taste:whitespace-pre-wrap taste:px-1.5 taste:py-0.5 ${
                                                line.type === 'added'
                                                    ? 'taste:bg-emerald-500/15 taste:text-emerald-800 dark:taste:text-emerald-300'
                                                    : line.type === 'removed'
                                                      ? 'taste:bg-rose-500/15 taste:text-rose-800 dark:taste:text-rose-300'
                                                      : 'taste:text-muted-foreground'
                                            }`}
                                        >
                                            {line.type === 'added' ? '+ ' : line.type === 'removed' ? '- ' : '  '}
                                            {line.text || ' '}
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}

                        {diff.notes.changed && (
                            <div className="taste:flex taste:flex-col taste:gap-1">
                                <h3 className="taste:text-xs taste:font-semibold taste:uppercase taste:tracking-wide taste:text-muted-foreground">
                                    Notes changed
                                </h3>
                                <p className="taste:text-xs taste:text-muted-foreground">
                                    Before: {diff.notes.baseline || '—'} · After: {diff.notes.candidate || '—'}
                                </p>
                            </div>
                        )}
                    </>
                )}
            </CardContent>
        </Card>
    );
}
