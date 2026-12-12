import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Badge,
    Button,
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@imajiner/admin-sdk/ui';
import { CheckCircle2, Copy, GitCompareArrows, Lock, SlidersHorizontal, Sparkles } from 'lucide-react';
import { ScreenshotFlyout } from '@/components/library/ScreenshotFlyout.tsx';
import { CommentInterpretations } from '@/components/profile/CommentInterpretations.tsx';
import { ProjectShell } from '@/components/ProjectShell.tsx';
import { ProfileStatusBadge, formatDateTime } from '@/components/StatusBadge.tsx';
import { MoodboardMasonry } from '@/components/profile/MoodboardMasonry.tsx';
import { NarrativeAndInsights } from '@/components/profile/NarrativeAndInsights.tsx';
import { ProfileDiffPanel } from '@/components/profile/ProfileDiffPanel.tsx';
import { TasteColumnsBoard } from '@/components/profile/TasteColumnsBoard.tsx';
import { TraitChipModal } from '@/components/profile/TraitChipModal.tsx';
import { UnclearPanel } from '@/components/profile/UnclearPanel.tsx';
import type {
    ClaimReviewKind,
    EvidenceDesign,
    MoodboardCard,
    ProfileBoardProps,
    TraitChip,
    TraitDirection,
    UnclearItem,
} from '@/types/profile.ts';

interface PreviewTarget {
    title: string;
    subtitle?: string;
    imageUrl: string | null;
}

export default function ProjectsProfile({
    project,
    canManage,
    canRunCreate,
    versions,
    confirmedProfileVersion,
    activeSessionStatus,
    diffAgainstConfirmed,
    diffAgainstPrevious,
    profile,
}: ProfileBoardProps) {
    const [busy, setBusy] = useState(false);
    const [selectedChip, setSelectedChip] = useState<TraitChip | null>(null);
    const [previewTarget, setPreviewTarget] = useState<PreviewTarget | null>(null);
    const [showDiff, setShowDiff] = useState(Boolean(diffAgainstConfirmed?.has_changes));
    const [showPreviousDiff, setShowPreviousDiff] = useState(false);

    const runPost = (path: string, data: Record<string, unknown> = {}) => {
        setBusy(true);
        router.post(adminUrl(path), data as never, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    const runPut = (path: string, data: Record<string, unknown>, onSuccess?: () => void) => {
        setBusy(true);
        router.put(adminUrl(path), data as never, {
            preserveScroll: true,
            onSuccess: () => onSuccess?.(),
            onFinish: () => setBusy(false),
        });
    };

    const handleSaveOverride = (feature: string, direction: TraitDirection, strength?: number) => {
        if (!profile) {
            return;
        }
        runPut(
            `taste/projects/${project.id}/profiles/${profile.id}/overrides`,
            {
                feature,
                direction,
                ...(strength !== undefined ? { strength } : {}),
            },
            () => setSelectedChip(null),
        );
    };

    const handleResetOverride = (feature: string) => {
        if (!profile) {
            return;
        }
        setBusy(true);
        router.delete(
            adminUrl(`taste/projects/${project.id}/profiles/${profile.id}/overrides/${encodeURIComponent(feature)}`),
            {
                preserveScroll: true,
                onSuccess: () => setSelectedChip(null),
                onFinish: () => setBusy(false),
            },
        );
    };

    const handleMoveChip = (chip: TraitChip, targetDirection: TraitDirection) => {
        if (!profile) {
            return;
        }
        runPut(`taste/projects/${project.id}/profiles/${profile.id}/overrides`, {
            feature: chip.feature,
            direction: targetDirection,
            strength: targetDirection === 'neutral' ? 0 : chip.weight > 0 ? chip.weight : 1.0,
        });
    };

    const handleQuickUnclearOverride = (item: UnclearItem, direction: TraitDirection) => {
        if (!profile) {
            return;
        }
        runPut(`taste/projects/${project.id}/profiles/${profile.id}/overrides`, {
            feature: item.feature,
            direction,
            strength: direction === 'neutral' ? 0 : 1.0,
        });
    };

    const handleMoodboardAction = (designId: string, action: 'pin' | 'unpin' | 'exclude' | 'restore') => {
        if (!profile) {
            return;
        }
        runPut(`taste/projects/${project.id}/profiles/${profile.id}/moodboard`, {
            design_id: designId,
            action,
        });
    };

    const handleSaveNarrative = (narrativeMd: string) => {
        if (!profile) {
            return;
        }
        runPut(`taste/projects/${project.id}/profiles/${profile.id}/narrative`, {
            narrative_md: narrativeMd,
        });
    };

    const handleSaveNotes = (notes: string) => {
        if (!profile) {
            return;
        }
        runPut(`taste/projects/${project.id}/profiles/${profile.id}/notes`, {
            notes,
        });
    };

    const handleRegenerate = (replaceNarrative: boolean) => {
        if (!profile) {
            return;
        }
        runPost(`taste/projects/${project.id}/profiles/${profile.id}/regenerate`, {
            replace_narrative: replaceNarrative,
        });
    };

    const handleRefine = (focus: string[] = [], targeted = false) => {
        if (!profile) {
            return;
        }
        runPost(`taste/projects/${project.id}/profiles/${profile.id}/refine`, { focus, targeted });
    };

    const handleMarkClaim = (chip: TraitChip, review: ClaimReviewKind) => {
        if (!profile) {
            return;
        }
        runPut(`taste/projects/${project.id}/profiles/${profile.id}/claim-reviews`, {
            feature: chip.feature,
            review,
        });
    };

    const handleCorrectComment = (swipeId: string, group: string, direction: 'like' | 'dislike' | null) => {
        if (!profile) {
            return;
        }
        runPut(`taste/projects/${project.id}/profiles/${profile.id}/comment-corrections`, {
            swipe_id: swipeId,
            group,
            direction,
        });
    };

    const handleConfirm = () => {
        if (!profile) {
            return;
        }
        runPost(`taste/projects/${project.id}/profiles/${profile.id}/confirm`);
    };

    const handleBranch = () => {
        if (!profile) {
            return;
        }
        runPost(`taste/projects/${project.id}/profiles/${profile.id}/branch`);
    };

    const openEvidencePreview = (design: EvidenceDesign) => {
        setPreviewTarget({
            title: design.site_name,
            subtitle: design.url,
            imageUrl: design.full_url ?? design.fold_url ?? design.thumb_url,
        });
    };

    const openMoodboardPreview = (card: MoodboardCard) => {
        setPreviewTarget({
            title: card.site_name,
            subtitle: card.url,
            imageUrl: card.full_url ?? card.fold_url ?? card.thumb_url,
        });
    };

    return (
        <>
            <Head title={`${project.name} — Profile`} />

            <ProjectShell project={project} activeTab="profile" canManage={canManage}>
                {profile === null ? (
                    <Card>
                        <CardHeader>
                            <CardTitle>No taste profile yet</CardTitle>
                            <CardDescription>
                                Profiles are written automatically once an evaluation session concludes.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="taste:flex taste:flex-wrap taste:items-center taste:gap-3">
                            {canManage && activeSessionStatus === 'concluded' ? (
                                <Button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => runPost(`taste/projects/${project.id}/profile/generate`)}
                                >
                                    <Sparkles className="taste:mr-1.5 taste:size-4" />
                                    {busy ? 'Generating…' : 'Generate profile now'}
                                </Button>
                            ) : (
                                <Button variant="outline" asChild>
                                    <Link href={adminUrl(`taste/projects/${project.id}/evaluation`)}>
                                        Go to evaluation
                                    </Link>
                                </Button>
                            )}
                        </CardContent>
                    </Card>
                ) : (
                    <div className="taste:flex taste:flex-col taste:gap-6">
                        <div className="taste:flex taste:flex-col taste:gap-4 taste:rounded-lg taste:border taste:border-border taste:bg-card taste:p-4">
                            <div className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-3">
                                <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                    <span className="taste:text-sm taste:font-semibold taste:text-foreground">
                                        Profile v{profile.version}
                                    </span>
                                    <ProfileStatusBadge status={profile.status} />
                                    {profile.overrides_count > 0 && (
                                        <Badge variant="outline">{profile.overrides_count} overrides</Badge>
                                    )}
                                    {profile.confirmed_at && (
                                        <span className="taste:text-xs taste:text-muted-foreground">
                                            Confirmed {formatDateTime(profile.confirmed_at)}
                                            {profile.confirmed_by ? ` by ${profile.confirmed_by.name}` : ''}
                                        </span>
                                    )}
                                </div>

                                <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                    {diffAgainstConfirmed && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant={showDiff ? 'secondary' : 'outline'}
                                            onClick={() => setShowDiff((prev) => !prev)}
                                        >
                                            <GitCompareArrows className="taste:mr-1.5 taste:size-3.5" />
                                            {showDiff
                                                ? 'Hide diff'
                                                : `Diff vs v${confirmedProfileVersion ?? diffAgainstConfirmed.baseline_version}`}
                                        </Button>
                                    )}

                                    {canManage && profile.can_refine && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={busy}
                                            onClick={() => handleRefine()}
                                        >
                                            <SlidersHorizontal className="taste:mr-1.5 taste:size-3.5" />
                                            Refine with more swipes
                                        </Button>
                                    )}

                                    {canManage && profile.status === 'draft' && (
                                        <Button type="button" size="sm" disabled={busy} onClick={handleConfirm}>
                                            <CheckCircle2 className="taste:mr-1.5 taste:size-3.5" />
                                            {busy ? 'Confirming…' : 'Confirm profile'}
                                        </Button>
                                    )}

                                    {canManage && profile.status !== 'draft' && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={busy}
                                            onClick={handleBranch}
                                        >
                                            <Copy className="taste:mr-1.5 taste:size-3.5" />
                                            Create editable draft
                                        </Button>
                                    )}

                                    {canRunCreate && project.confirmed_profile_id && (
                                        <Button type="button" size="sm" variant="outline" asChild>
                                            <Link href={adminUrl(`taste/projects/${project.id}/create`)}>
                                                Open Create
                                            </Link>
                                        </Button>
                                    )}
                                </div>
                            </div>

                            {versions.length > 1 && (
                                <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2 taste:border-t taste:border-border taste:pt-3">
                                    <span className="taste:text-xs taste:font-medium taste:text-muted-foreground">
                                        Versions:
                                    </span>
                                    {versions.map((ver) => {
                                        const isCurrent = ver.id === profile.id;
                                        return (
                                            <Link
                                                key={ver.id}
                                                href={adminUrl(`taste/projects/${project.id}/profiles/${ver.id}`)}
                                                className={`taste:inline-flex taste:items-center taste:gap-1.5 taste:rounded-md taste:border taste:px-2.5 taste:py-1 taste:text-xs taste:transition-colors ${
                                                    isCurrent
                                                        ? 'taste:border-primary taste:bg-accent-tint taste:font-medium taste:text-foreground'
                                                        : 'taste:border-border taste:text-muted-foreground hover:taste:bg-muted hover:taste:text-foreground'
                                                }`}
                                            >
                                                <span>v{ver.version}</span>
                                                <ProfileStatusBadge status={ver.status} />
                                            </Link>
                                        );
                                    })}
                                </div>
                            )}

                            {profile.status !== 'draft' && canManage && (
                                <div className="taste:flex taste:items-center taste:gap-2 taste:rounded-md taste:border taste:border-border taste:bg-muted/30 taste:px-3 taste:py-2 taste:text-xs taste:text-muted-foreground">
                                    <Lock className="taste:size-3.5 taste:shrink-0" />
                                    <span>
                                        This version is locked ({profile.status}). Any edit automatically branches a new
                                        draft version (copy-on-write) so the confirmed profile stays intact.
                                    </span>
                                </div>
                            )}

                            {profile.draft_stale && (
                                <div
                                    className="taste:flex taste:items-center taste:gap-2 taste:rounded-md taste:border taste:border-amber-600/40 taste:bg-amber-50/70 taste:px-3 taste:py-2 taste:text-xs taste:text-amber-900 dark:taste:bg-amber-950/40 dark:taste:text-amber-100"
                                    data-testid="draft-stale-banner"
                                    role="status"
                                >
                                    <span>
                                        This draft was written before the latest comment evidence landed. It is marked
                                        stale — regenerating or correcting a comment reading will rebuild it.
                                    </span>
                                </div>
                            )}
                        </div>

                        {diffAgainstPrevious?.has_changes && (
                            <div className="taste:flex taste:justify-end">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={showPreviousDiff ? 'secondary' : 'outline'}
                                    onClick={() => setShowPreviousDiff((prev) => !prev)}
                                >
                                    <GitCompareArrows className="taste:mr-1.5 taste:size-3.5" />
                                    {showPreviousDiff ? 'Hide changes from previous draft' : 'What changed since previous draft'}
                                </Button>
                            </div>
                        )}

                        {showPreviousDiff && diffAgainstPrevious && <ProfileDiffPanel diff={diffAgainstPrevious} />}

                        {showDiff && diffAgainstConfirmed && <ProfileDiffPanel diff={diffAgainstConfirmed} />}

                        <TasteColumnsBoard
                            columns={profile.columns}
                            canManage={canManage}
                            busy={busy}
                            onMoveChip={handleMoveChip}
                            onSelectChip={setSelectedChip}
                        />

                        <UnclearPanel
                            items={profile.unclear}
                            canRefine={profile.can_refine}
                            canManage={canManage}
                            busy={busy}
                            onRefineAll={() => handleRefine()}
                            onRefineAttribute={(attr) => handleRefine([attr])}
                            onQuickOverride={handleQuickUnclearOverride}
                        />

                        <CommentInterpretations
                            interpretations={profile.comment_interpretations ?? []}
                            canManage={canManage}
                            busy={busy}
                            onCorrect={handleCorrectComment}
                        />

                        <MoodboardMasonry
                            liked={profile.moodboard.liked}
                            excluded={profile.moodboard.excluded}
                            canManage={canManage}
                            busy={busy}
                            onAction={handleMoodboardAction}
                            onPreview={openMoodboardPreview}
                        />

                        <NarrativeAndInsights
                            profile={profile}
                            canManage={canManage}
                            busy={busy}
                            onSaveNarrative={handleSaveNarrative}
                            onSaveNotes={handleSaveNotes}
                            onRegenerate={handleRegenerate}
                        />
                    </div>
                )}

                <TraitChipModal
                    chip={selectedChip}
                    canManage={canManage}
                    busy={busy}
                    onClose={() => setSelectedChip(null)}
                    onSaveOverride={handleSaveOverride}
                    onResetOverride={handleResetOverride}
                    onPreviewEvidence={openEvidencePreview}
                    onMarkClaim={handleMarkClaim}
                    onRefineTargeted={(chip) => handleRefine([chip.attribute], true)}
                />

                <ScreenshotFlyout
                    open={previewTarget !== null}
                    onClose={() => setPreviewTarget(null)}
                    title={previewTarget?.title ?? ''}
                    subtitle={previewTarget?.subtitle}
                    imageUrl={previewTarget?.imageUrl ?? null}
                />
            </ProjectShell>
        </>
    );
}
