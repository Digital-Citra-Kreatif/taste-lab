import { Link, router, useForm } from '@inertiajs/react';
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
    Label,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
    Separator,
    Textarea,
} from '@imajiner/admin-sdk/ui';
import { type ChangeEvent, type FormEvent, useState } from 'react';
import { formatDateTime, SessionStatusBadge } from '@/components/StatusBadge.tsx';
import type {
    EarlierProjectOption,
    ProjectItem,
    SessionStartMode,
    SessionSummary,
} from '@/types/projects.ts';

interface EvaluationPanelProps {
    project: ProjectItem;
    sessions: SessionSummary[];
    earlierProjects: EarlierProjectOption[];
    canManage: boolean;
}

function startModeLabel(session: SessionSummary): string {
    switch (session.start_mode) {
        case 'blank':
            return 'Blank';
        case 'from_project':
            return session.start_from_project
                ? `From ${session.start_from_project.name}`
                : 'From an earlier project';
        case 'continue':
            return 'Continue last session';
    }
}

function StartModeSelector({
    idPrefix,
    startMode,
    onStartModeChange,
    selectedProfileId,
    onProfileIdChange,
    earlierProjects,
    canContinue,
    continueLabel,
    error,
}: {
    idPrefix: string;
    startMode: SessionStartMode;
    onStartModeChange: (mode: SessionStartMode) => void;
    selectedProfileId: string;
    onProfileIdChange: (profileId: string) => void;
    earlierProjects: EarlierProjectOption[];
    canContinue: boolean;
    continueLabel: string;
    error?: string;
}) {
    const selectedEarlier = earlierProjects.find((p) => p.confirmed_profile_id === selectedProfileId);

    return (
        <div className="taste:flex taste:flex-col taste:gap-3">
            <div className="taste:flex taste:flex-col taste:gap-2" role="radiogroup" aria-label="Starting point">
                <label
                    htmlFor={`${idPrefix}-mode-blank`}
                    className={`taste:flex taste:cursor-pointer taste:items-start taste:gap-3 taste:rounded-lg taste:border taste:p-3 taste:transition-colors ${
                        startMode === 'blank'
                            ? 'taste:border-primary taste:bg-accent-tint'
                            : 'taste:border-border hover:taste:bg-muted/40'
                    }`}
                >
                    <input
                        id={`${idPrefix}-mode-blank`}
                        type="radio"
                        name={`${idPrefix}_start_mode`}
                        value="blank"
                        checked={startMode === 'blank'}
                        onChange={() => onStartModeChange('blank')}
                        className="taste:mt-1 taste:accent-primary"
                    />
                    <div className="taste:flex taste:flex-col taste:gap-0.5">
                        <span className="taste:text-sm taste:font-medium taste:text-foreground">Blank</span>
                        <span className="taste:text-xs taste:text-muted-foreground">
                            Neutral prior and a broad cold-start round across visual styles.
                        </span>
                    </div>
                </label>

                <label
                    htmlFor={`${idPrefix}-mode-from-project`}
                    className={`taste:flex taste:cursor-pointer taste:items-start taste:gap-3 taste:rounded-lg taste:border taste:p-3 taste:transition-colors ${
                        startMode === 'from_project'
                            ? 'taste:border-primary taste:bg-accent-tint'
                            : 'taste:border-border hover:taste:bg-muted/40'
                    }`}
                >
                    <input
                        id={`${idPrefix}-mode-from-project`}
                        type="radio"
                        name={`${idPrefix}_start_mode`}
                        value="from_project"
                        checked={startMode === 'from_project'}
                        onChange={() => onStartModeChange('from_project')}
                        className="taste:mt-1 taste:accent-primary"
                    />
                    <div className="taste:flex taste:flex-col taste:gap-0.5">
                        <span className="taste:text-sm taste:font-medium taste:text-foreground">
                            From an earlier project
                        </span>
                        <span className="taste:text-xs taste:text-muted-foreground">
                            Start from another project&apos;s confirmed taste profile with widened variance.
                        </span>
                    </div>
                </label>

                <label
                    htmlFor={`${idPrefix}-mode-continue`}
                    className={`taste:flex taste:items-start taste:gap-3 taste:rounded-lg taste:border taste:p-3 taste:transition-colors ${
                        !canContinue
                            ? 'taste:cursor-not-allowed taste:border-border taste:opacity-50'
                            : startMode === 'continue'
                              ? 'taste:cursor-pointer taste:border-primary taste:bg-accent-tint'
                              : 'taste:cursor-pointer taste:border-border hover:taste:bg-muted/40'
                    }`}
                >
                    <input
                        id={`${idPrefix}-mode-continue`}
                        type="radio"
                        name={`${idPrefix}_start_mode`}
                        value="continue"
                        disabled={!canContinue}
                        checked={startMode === 'continue'}
                        onChange={() => onStartModeChange('continue')}
                        className="taste:mt-1 taste:accent-primary"
                    />
                    <div className="taste:flex taste:flex-col taste:gap-0.5">
                        <span className="taste:text-sm taste:font-medium taste:text-foreground">
                            {continueLabel}
                        </span>
                        <span className="taste:text-xs taste:text-muted-foreground">
                            Carry forward the posterior weights from the previous session.
                        </span>
                    </div>
                </label>
            </div>

            {startMode === 'from_project' && (
                <div className="taste:flex taste:flex-col taste:gap-2 taste:rounded-lg taste:border taste:border-border taste:bg-muted/20 taste:p-3">
                    <Label htmlFor={`${idPrefix}-earlier-project`}>Earlier project with a confirmed profile</Label>
                    {earlierProjects.length === 0 ? (
                        <p className="taste:text-xs taste:text-muted-foreground">
                            No other projects have a confirmed profile yet. Confirm a profile on a project before
                            inheriting from it.
                        </p>
                    ) : (
                        <>
                            <Select value={selectedProfileId} onValueChange={onProfileIdChange}>
                                <SelectTrigger id={`${idPrefix}-earlier-project`}>
                                    <SelectValue placeholder="Choose a project…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {earlierProjects.map((option) => (
                                        <SelectItem key={option.confirmed_profile_id} value={option.confirmed_profile_id}>
                                            {option.name}
                                            {option.client_name ? ` — ${option.client_name}` : ''}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            {selectedEarlier && (
                                <div className="taste:text-xs taste:text-muted-foreground">
                                    <span>
                                        {selectedEarlier.industry_label ?? 'Unspecified industry'} · Confirmed{' '}
                                        {formatDateTime(selectedEarlier.confirmed_at)}
                                    </span>
                                    {selectedEarlier.summary && (
                                        <p className="taste:mt-1 taste:text-foreground/80">{selectedEarlier.summary}</p>
                                    )}
                                </div>
                            )}
                        </>
                    )}
                </div>
            )}

            {error && <p className="taste:text-xs taste:text-destructive">{error}</p>}
        </div>
    );
}

export function EvaluationPanel({ project, sessions, earlierProjects, canManage }: EvaluationPanelProps) {
    const activeSession = project.active_session;
    const archivedSessions = sessions.filter((session) => session.status === 'archived');
    const isDone = project.status === 'done';

    const [resetFlyoutOpen, setResetFlyoutOpen] = useState(false);
    const [busyAction, setBusyAction] = useState<string | null>(null);

    const startForm = useForm<{ start_mode: SessionStartMode; start_from_profile_id: string }>({
        start_mode: 'blank',
        start_from_profile_id: earlierProjects[0]?.confirmed_profile_id ?? '',
    });

    const resetForm = useForm<{
        reason: string;
        start_mode: SessionStartMode;
        start_from_profile_id: string;
    }>({
        reason: '',
        start_mode: 'blank',
        start_from_profile_id: earlierProjects[0]?.confirmed_profile_id ?? '',
    });

    const handleStart = (event: FormEvent) => {
        event.preventDefault();
        startForm.post(adminUrl(`taste/projects/${project.id}/sessions/start`), {
            preserveScroll: true,
        });
    };

    const handleReset = (event: FormEvent) => {
        event.preventDefault();
        resetForm.post(adminUrl(`taste/projects/${project.id}/sessions/reset`), {
            preserveScroll: true,
            onSuccess: () => {
                setResetFlyoutOpen(false);
                resetForm.reset('reason');
            },
        });
    };

    const handleConclude = (sessionId: string) => {
        setBusyAction(`conclude:${sessionId}`);
        router.post(
            adminUrl(`taste/projects/${project.id}/sessions/${sessionId}/conclude`),
            {},
            { preserveScroll: true, onFinish: () => setBusyAction(null) },
        );
    };

    const handleReopen = (sessionId: string) => {
        setBusyAction(`reopen:${sessionId}`);
        router.post(
            adminUrl(`taste/projects/${project.id}/sessions/${sessionId}/reopen`),
            {},
            { preserveScroll: true, onFinish: () => setBusyAction(null) },
        );
    };

    const handleRestore = (sessionId: string) => {
        setBusyAction(`restore:${sessionId}`);
        router.post(
            adminUrl(`taste/projects/${project.id}/sessions/${sessionId}/restore`),
            {},
            { preserveScroll: true, onFinish: () => setBusyAction(null) },
        );
    };

    const confidencePct = activeSession?.convergence?.confidence
        ? Math.round(Math.min(1, Math.max(0, activeSession.convergence.confidence)) * 100)
        : 0;

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            {activeSession ? (
                <Card>
                    <CardHeader className="taste:flex taste:flex-col taste:gap-3 taste:sm:flex-row taste:sm:items-start taste:sm:justify-between">
                        <div className="taste:flex taste:flex-col taste:gap-1">
                            <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                <CardTitle>Current session</CardTitle>
                                <SessionStatusBadge status={activeSession.status} />
                            </div>
                            <CardDescription>
                                Started {formatDateTime(activeSession.created_at)} · {startModeLabel(activeSession)} ·
                                Taxonomy v{activeSession.taxonomy_version}
                            </CardDescription>
                        </div>

                        {canManage && !isDone && (
                            <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                {activeSession.status === 'running' ? (
                                    <>
                                        <Button asChild>
                                            <Link href={adminUrl(`taste/projects/${project.id}/swipe`)}>
                                                {activeSession.swipes_count > 0 ? 'Resume swiping' : 'Start swiping'}
                                            </Link>
                                        </Button>
                                        {activeSession.can_conclude ? (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                disabled={busyAction !== null}
                                                onClick={() => handleConclude(activeSession.id)}
                                            >
                                                {busyAction === `conclude:${activeSession.id}` ? 'Concluding…' : 'Conclude'}
                                            </Button>
                                        ) : (
                                            <span className="taste:text-xs taste:text-muted-foreground" data-testid="conclude-locked-hint">
                                                Conclude unlocks at {activeSession.min_swipes ?? 30} ratings (
                                                {activeSession.non_skip_swipes ?? 0} so far)
                                            </span>
                                        )}
                                    </>
                                ) : (
                                    <>
                                        <Button
                                            type="button"
                                            disabled={busyAction !== null}
                                            onClick={() => handleReopen(activeSession.id)}
                                        >
                                            {busyAction === `reopen:${activeSession.id}` ? 'Resuming…' : 'Keep going'}
                                        </Button>
                                        <Button variant="outline" asChild>
                                            <Link href={adminUrl(`taste/projects/${project.id}/profile`)}>
                                                Review profile
                                            </Link>
                                        </Button>
                                    </>
                                )}

                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setResetFlyoutOpen(true)}
                                >
                                    Reset…
                                </Button>
                            </div>
                        )}
                    </CardHeader>

                    <CardContent className="taste:flex taste:flex-col taste:gap-4">
                        <div className="taste:flex taste:flex-col taste:gap-2">
                            <div className="taste:flex taste:items-center taste:justify-between taste:text-sm">
                                <span className="taste:font-medium taste:text-foreground">Model confidence</span>
                                <span className="taste:tabular-nums taste:text-muted-foreground">
                                    {activeSession.convergence?.confidence != null
                                        ? `${confidencePct}%`
                                        : 'Waiting for swipes'}
                                </span>
                            </div>
                            <div
                                className="taste:h-2 taste:w-full taste:overflow-hidden taste:rounded-full taste:bg-muted"
                                role="progressbar"
                                aria-valuenow={confidencePct}
                                aria-valuemin={0}
                                aria-valuemax={100}
                                aria-label="Evaluation confidence"
                            >
                                <div
                                    className="taste:h-full taste:bg-primary taste:transition-all"
                                    style={{ width: `${confidencePct}%` }}
                                />
                            </div>
                            <p className="taste:text-xs taste:text-muted-foreground">
                                Round {activeSession.round} · {activeSession.non_skip_swipes ?? activeSession.swipes_count}{' '}
                                ratings recorded
                                {activeSession.stop_reason
                                    ? ` · stopped (${activeSession.stop_reason})`
                                    : ` · draft review at ${activeSession.min_swipes ?? 30} ratings`}
                            </p>
                        </div>

                        <Separator />

                        <dl className="taste:grid taste:grid-cols-1 taste:gap-3 taste:text-sm taste:sm:grid-cols-3">
                            <div>
                                <dt className="taste:text-xs taste:text-muted-foreground">Session ID</dt>
                                <dd className="taste:font-mono taste:text-xs taste:text-foreground">{activeSession.id}</dd>
                            </div>
                            <div>
                                <dt className="taste:text-xs taste:text-muted-foreground">RNG seed</dt>
                                <dd className="taste:font-mono taste:text-xs taste:text-foreground">
                                    {activeSession.seed ?? '—'}
                                </dd>
                            </div>
                            <div>
                                <dt className="taste:text-xs taste:text-muted-foreground">Concluded</dt>
                                <dd className="taste:text-xs taste:text-foreground">
                                    {formatDateTime(activeSession.concluded_at)}
                                </dd>
                            </div>
                        </dl>
                    </CardContent>
                </Card>
            ) : isDone ? (
                <Card>
                    <CardHeader>
                        <CardTitle>Evaluation closed</CardTitle>
                        <CardDescription>
                            This project is marked done. New sessions, resets, and restores are locked.
                        </CardDescription>
                    </CardHeader>
                </Card>
            ) : canManage ? (
                <Card>
                    <CardHeader>
                        <CardTitle>Start an evaluation</CardTitle>
                        <CardDescription>
                            Choose a starting point for the preference model. One session is active at a time.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={handleStart} className="taste:flex taste:flex-col taste:gap-4">
                            <StartModeSelector
                                idPrefix="start"
                                startMode={startForm.data.start_mode}
                                onStartModeChange={(mode) => startForm.setData('start_mode', mode)}
                                selectedProfileId={startForm.data.start_from_profile_id}
                                onProfileIdChange={(id) => startForm.setData('start_from_profile_id', id)}
                                earlierProjects={earlierProjects}
                                canContinue={sessions.length > 0}
                                continueLabel="Continue this project's last session"
                                error={startForm.errors.start_mode ?? startForm.errors.start_from_profile_id}
                            />

                            <div className="taste:flex taste:justify-end">
                                <Button
                                    type="submit"
                                    disabled={
                                        startForm.processing ||
                                        (startForm.data.start_mode === 'from_project' &&
                                            startForm.data.start_from_profile_id === '')
                                    }
                                >
                                    {startForm.processing ? 'Starting…' : 'Start evaluation'}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            ) : (
                <Card>
                    <CardHeader>
                        <CardTitle>No active session</CardTitle>
                        <CardDescription>No evaluation session has been started for this project yet.</CardDescription>
                    </CardHeader>
                </Card>
            )}

            <Card>
                <CardHeader>
                    <CardTitle>Archived sessions</CardTitle>
                    <CardDescription>
                        Resetting archives the active session without deleting swipes or past profiles. Restoring an
                        archived session archives the current one.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {archivedSessions.length === 0 ? (
                        <p className="taste:text-sm taste:text-muted-foreground">No archived sessions.</p>
                    ) : (
                        <div className="taste:flex taste:flex-col taste:divide-y taste:divide-border">
                            {archivedSessions.map((session) => (
                                <div
                                    key={session.id}
                                    className="taste:flex taste:flex-col taste:gap-3 taste:py-3 taste:first:pt-0 taste:last:pb-0 taste:sm:flex-row taste:sm:items-center taste:sm:justify-between"
                                >
                                    <div className="taste:flex taste:flex-col taste:gap-1">
                                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                            <span className="taste:text-sm taste:font-medium taste:text-foreground">
                                                {startModeLabel(session)}
                                            </span>
                                            <Badge variant="secondary">Round {session.round}</Badge>
                                            <span className="taste:text-xs taste:text-muted-foreground">
                                                {session.swipes_count} swipes
                                            </span>
                                        </div>
                                        <div className="taste:text-xs taste:text-muted-foreground">
                                            Archived {formatDateTime(session.archived_at)}
                                            {session.archived_by ? ` by ${session.archived_by.name}` : ''}
                                            {session.archived_reason ? ` — “${session.archived_reason}”` : ''}
                                        </div>
                                        <div className="taste:font-mono taste:text-[11px] taste:text-muted-foreground">
                                            {session.id}
                                        </div>
                                    </div>

                                    {canManage && !isDone && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            disabled={busyAction !== null}
                                            onClick={() => handleRestore(session.id)}
                                            className="taste:self-start taste:sm:self-auto"
                                        >
                                            {busyAction === `restore:${session.id}` ? 'Restoring…' : 'Restore'}
                                        </Button>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>

            <Dialog open={resetFlyoutOpen} onOpenChange={setResetFlyoutOpen}>
                <DialogContent className="taste:top-0 taste:right-0 taste:bottom-0 taste:left-auto taste:flex taste:h-dvh taste:w-full taste:max-w-md taste:translate-x-0 taste:translate-y-0 taste:flex-col taste:justify-between taste:gap-0 taste:overflow-y-auto taste:rounded-none taste:p-6 taste:sm:rounded-l-xl">
                    <form onSubmit={handleReset} className="taste:flex taste:h-full taste:flex-col taste:justify-between taste:gap-6">
                        <div className="taste:flex taste:flex-col taste:gap-5">
                            <DialogHeader className="taste:pr-6 taste:text-left">
                                <DialogTitle>Reset evaluation</DialogTitle>
                                <DialogDescription>
                                    The current session will be archived (never deleted) and any profiles from it marked
                                    superseded. A fresh session will start immediately.
                                </DialogDescription>
                            </DialogHeader>

                            <div className="taste:flex taste:flex-col taste:gap-2">
                                <Label htmlFor="reset-reason">Reason (optional)</Label>
                                <Textarea
                                    id="reset-reason"
                                    rows={3}
                                    value={resetForm.data.reason}
                                    onChange={(event: ChangeEvent<HTMLTextAreaElement>) =>
                                        resetForm.setData('reason', event.target.value)
                                    }
                                    placeholder="e.g. Client shifted creative direction toward editorial minimal"
                                    aria-invalid={Boolean(resetForm.errors.reason)}
                                />
                                {resetForm.errors.reason && (
                                    <p className="taste:text-xs taste:text-destructive">{resetForm.errors.reason}</p>
                                )}
                            </div>

                            <div className="taste:flex taste:flex-col taste:gap-2">
                                <Label>New session starting point</Label>
                                <StartModeSelector
                                    idPrefix="reset"
                                    startMode={resetForm.data.start_mode}
                                    onStartModeChange={(mode) => resetForm.setData('start_mode', mode)}
                                    selectedProfileId={resetForm.data.start_from_profile_id}
                                    onProfileIdChange={(id) => resetForm.setData('start_from_profile_id', id)}
                                    earlierProjects={earlierProjects}
                                    canContinue={Boolean(activeSession)}
                                    continueLabel="Continue from current session's posterior"
                                    error={resetForm.errors.start_mode ?? resetForm.errors.start_from_profile_id}
                                />
                            </div>
                        </div>

                        <DialogFooter className="taste:border-t taste:border-border taste:pt-4">
                            <Button type="button" variant="outline" onClick={() => setResetFlyoutOpen(false)}>
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={
                                    resetForm.processing ||
                                    (resetForm.data.start_mode === 'from_project' &&
                                        resetForm.data.start_from_profile_id === '')
                                }
                            >
                                {resetForm.processing ? 'Resetting…' : 'Archive & start new session'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}
