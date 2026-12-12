import { Button, Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import { MessageSquare } from 'lucide-react';
import type { CommentInterpretation } from '@/types/profile.ts';

interface CommentInterpretationsProps {
    interpretations: CommentInterpretation[];
    canManage: boolean;
    busy: boolean;
    onCorrect: (swipeId: string, group: string, direction: 'like' | 'dislike' | null) => void;
}

const DIRECTIONS: Array<{ value: 'like' | 'dislike' | null; label: string }> = [
    { value: 'like', label: 'Praises' },
    { value: 'dislike', label: 'Criticizes' },
    { value: null, label: 'Not mentioned' },
];

export function CommentInterpretations({
    interpretations,
    canManage,
    busy,
    onCorrect,
}: CommentInterpretationsProps) {
    if (interpretations.length === 0) {
        return null;
    }

    return (
        <Card data-testid="comment-interpretations">
            <CardHeader className="taste:pb-3">
                <CardTitle className="taste:flex taste:items-center taste:gap-2 taste:text-base">
                    <MessageSquare className="taste:size-4" />
                    How Jev read your comments
                </CardTitle>
                <CardDescription className="taste:text-xs">
                    Correct any reading that does not match what you meant — the profile evidence rebuilds from the
                    correction.
                </CardDescription>
            </CardHeader>
            <CardContent className="taste:flex taste:flex-col taste:gap-3">
                {interpretations.map((item) => (
                    <div
                        key={item.swipe_id}
                        className="taste:rounded-lg taste:border taste:border-border taste:p-3"
                        data-testid="comment-interpretation"
                    >
                        <p className="taste:text-sm taste:text-foreground">“{item.comment}”</p>
                        {item.design_label && (
                            <p className="taste:mt-1 taste:text-xs taste:text-muted-foreground">
                                On {item.design_label}
                            </p>
                        )}
                        <div className="taste:mt-2.5 taste:flex taste:flex-col taste:gap-2">
                            {item.groups.map((group) => (
                                <div
                                    key={group.group}
                                    className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-2"
                                >
                                    <span className="taste:text-xs taste:text-muted-foreground">
                                        <span className="taste:font-medium taste:text-foreground">{group.group}</span>{' '}
                                        read as{' '}
                                        <span className="taste:font-medium taste:text-foreground">
                                            {group.applied_direction ?? group.choice ?? 'not mentioned'}
                                        </span>
                                        {group.corrected ? ' (corrected)' : ''}
                                    </span>
                                    {canManage && (
                                        <span className="taste:flex taste:gap-1">
                                            {DIRECTIONS.map((dir) => {
                                                const active = (group.applied_direction ?? null) === dir.value;
                                                return (
                                                    <Button
                                                        key={dir.label}
                                                        type="button"
                                                        size="sm"
                                                        variant={active ? 'default' : 'outline'}
                                                        disabled={busy || active}
                                                        onClick={() => onCorrect(item.swipe_id, group.group, dir.value)}
                                                        data-testid={`comment-correct-${group.group.toLowerCase()}-${dir.value ?? 'none'}`}
                                                    >
                                                        {dir.label}
                                                    </Button>
                                                );
                                            })}
                                        </span>
                                    )}
                                </div>
                            ))}
                        </div>
                    </div>
                ))}
            </CardContent>
        </Card>
    );
}
