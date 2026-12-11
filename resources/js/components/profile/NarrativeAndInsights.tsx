import { useEffect, useState } from 'react';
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
    Textarea,
} from '@imajiner/admin-sdk/ui';
import { RefreshCw } from 'lucide-react';
import { MarkdownPreview } from '@/components/MarkdownPreview.tsx';
import type { ProfileBoardData } from '@/types/profile.ts';

interface NarrativeAndInsightsProps {
    profile: ProfileBoardData;
    canManage: boolean;
    busy: boolean;
    onSaveNarrative: (narrativeMd: string) => void;
    onSaveNotes: (notes: string) => void;
    onRegenerate: (replaceNarrative: boolean) => void;
}

export function NarrativeAndInsights({
    profile,
    canManage,
    busy,
    onSaveNarrative,
    onSaveNotes,
    onRegenerate,
}: NarrativeAndInsightsProps) {
    const [editingNarrative, setEditingNarrative] = useState(false);
    const [narrativeDraft, setNarrativeDraft] = useState(profile.narrative_md);
    const [notesDraft, setNotesDraft] = useState(profile.notes);
    const [regenDialogOpen, setRegenDialogOpen] = useState(false);

    useEffect(() => {
        setNarrativeDraft(profile.narrative_md);
        setNotesDraft(profile.notes);
        setEditingNarrative(false);
    }, [profile.id, profile.narrative_md, profile.notes]);

    const handleRegenerateClick = () => {
        if (profile.narrative_edited) {
            setRegenDialogOpen(true);
            return;
        }
        onRegenerate(true);
    };

    const { writer_output: writer } = profile;

    return (
        <div className="taste:grid taste:grid-cols-1 taste:gap-6 taste:lg:grid-cols-3">
            <Card className="taste:lg:col-span-2">
                <CardHeader className="taste:flex taste:flex-row taste:flex-wrap taste:items-start taste:justify-between taste:gap-3">
                    <div>
                        <div className="taste:flex taste:items-center taste:gap-2">
                            <CardTitle>Taste narrative</CardTitle>
                            {profile.narrative_edited && <Badge variant="warning">Edited</Badge>}
                        </div>
                        <CardDescription>
                            Human-readable taste conclusion (Markdown). Edits persist across refinements and Create.
                        </CardDescription>
                    </div>
                    {canManage && (
                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={handleRegenerateClick}
                            >
                                <RefreshCw className="taste:mr-1.5 taste:size-3.5" />
                                Regenerate text
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => setEditingNarrative((prev) => !prev)}
                            >
                                {editingNarrative ? 'Preview' : 'Edit Markdown'}
                            </Button>
                        </div>
                    )}
                </CardHeader>
                <CardContent className="taste:flex taste:flex-col taste:gap-4">
                    {writer.summary && (
                        <p className="taste:rounded-md taste:border taste:border-border taste:bg-muted/30 taste:px-3.5 taste:py-2.5 taste:text-sm taste:font-medium taste:text-foreground">
                            {writer.summary}
                        </p>
                    )}

                    {writer.directions.length > 0 && (
                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                            <span className="taste:text-xs taste:font-medium taste:text-muted-foreground">
                                Directions:
                            </span>
                            {writer.directions.map((dir, index) => (
                                <Badge key={`${dir.name}-${index}`} variant="outline">
                                    {dir.name} ({Math.round(dir.share * 100)}%)
                                </Badge>
                            ))}
                        </div>
                    )}

                    {editingNarrative && canManage ? (
                        <div className="taste:flex taste:flex-col taste:gap-3">
                            <Textarea
                                rows={10}
                                value={narrativeDraft}
                                onChange={(e: { target: { value: string } }) => setNarrativeDraft(e.target.value)}
                                placeholder="Write the taste profile narrative in Markdown…"
                            />
                            <div className="taste:flex taste:justify-end taste:gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => {
                                        setNarrativeDraft(profile.narrative_md);
                                        setEditingNarrative(false);
                                    }}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={busy || narrativeDraft.trim() === ''}
                                    onClick={() => onSaveNarrative(narrativeDraft)}
                                >
                                    {busy ? 'Saving…' : 'Save narrative'}
                                </Button>
                            </div>
                        </div>
                    ) : (
                        <MarkdownPreview content={profile.narrative_md} />
                    )}

                    {(writer.tensions.length > 0 || writer.do.length > 0 || writer.dont.length > 0) && (
                        <div className="taste:grid taste:grid-cols-1 taste:gap-4 taste:border-t taste:border-border taste:pt-4 taste:md:grid-cols-2">
                            {writer.do.length > 0 && (
                                <div>
                                    <h3 className="taste:mb-2 taste:text-xs taste:font-semibold taste:uppercase taste:tracking-wide taste:text-emerald-700 dark:taste:text-emerald-400">
                                        Do
                                    </h3>
                                    <ul className="taste:list-disc taste:space-y-1 taste:pl-4 taste:text-sm taste:text-foreground">
                                        {writer.do.map((item, i) => (
                                            <li key={i}>{item}</li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {writer.dont.length > 0 && (
                                <div>
                                    <h3 className="taste:mb-2 taste:text-xs taste:font-semibold taste:uppercase taste:tracking-wide taste:text-rose-700 dark:taste:text-rose-400">
                                        Don&apos;t
                                    </h3>
                                    <ul className="taste:list-disc taste:space-y-1 taste:pl-4 taste:text-sm taste:text-foreground">
                                        {writer.dont.map((item, i) => (
                                            <li key={i}>{item}</li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {writer.tensions.length > 0 && (
                                <div className="taste:md:col-span-2">
                                    <h3 className="taste:mb-2 taste:text-xs taste:font-semibold taste:uppercase taste:tracking-wide taste:text-muted-foreground">
                                        Tensions
                                    </h3>
                                    <ul className="taste:list-disc taste:space-y-1 taste:pl-4 taste:text-sm taste:text-muted-foreground">
                                        {writer.tensions.map((item, i) => (
                                            <li key={i}>{item}</li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>
                    )}
                </CardContent>
            </Card>

            <div className="taste:flex taste:flex-col taste:gap-6">
                {writer.tokens_direction && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="taste:text-base">Tokens direction</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <dl className="taste:flex taste:flex-col taste:gap-3 taste:text-sm">
                                {(['type', 'palette', 'spacing', 'radius', 'imagery'] as const).map((key) => {
                                    const val = writer.tokens_direction?.[key];
                                    if (!val) {
                                        return null;
                                    }
                                    return (
                                        <div key={key}>
                                            <dt className="taste:text-xs taste:font-medium taste:capitalize taste:text-muted-foreground">
                                                {key}
                                            </dt>
                                            <dd className="taste:mt-0.5 taste:text-foreground">{val}</dd>
                                        </div>
                                    );
                                })}
                            </dl>
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle className="taste:text-base">Designer notes</CardTitle>
                        <CardDescription className="taste:text-xs">
                            Free-text context for the team and Create runs.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="taste:flex taste:flex-col taste:gap-3">
                        <Textarea
                            rows={5}
                            value={notesDraft}
                            disabled={!canManage || busy}
                            onChange={(e: { target: { value: string } }) => setNotesDraft(e.target.value)}
                            placeholder={canManage ? 'Add review notes, client caveats, or edge cases…' : 'No notes yet.'}
                        />
                        {canManage && (
                            <div className="taste:flex taste:justify-end">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={busy || notesDraft === profile.notes}
                                    onClick={() => onSaveNotes(notesDraft)}
                                >
                                    Save notes
                                </Button>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>

            <Dialog open={regenDialogOpen} onOpenChange={setRegenDialogOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Replace edited narrative?</DialogTitle>
                        <DialogDescription>
                            You manually edited the narrative on this profile version. Regenerating will re-run the
                            writer on your current effective profile. Choose whether to replace your edited narrative
                            or keep it while refreshing the structured insights.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setRegenDialogOpen(false)}>
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => {
                                setRegenDialogOpen(false);
                                onRegenerate(false);
                            }}
                        >
                            Keep my narrative
                        </Button>
                        <Button
                            type="button"
                            disabled={busy}
                            onClick={() => {
                                setRegenDialogOpen(false);
                                onRegenerate(true);
                            }}
                        >
                            Replace narrative
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
