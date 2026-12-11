import { useState } from 'react';
import { Badge, Button, Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import { EyeOff, Pin, RotateCcw, Sparkles } from 'lucide-react';
import type { MoodboardCard } from '@/types/profile.ts';

interface MoodboardMasonryProps {
    liked: MoodboardCard[];
    excluded: MoodboardCard[];
    canManage: boolean;
    busy: boolean;
    onAction: (designId: string, action: 'pin' | 'unpin' | 'exclude' | 'restore') => void;
    onPreview: (card: MoodboardCard) => void;
}

export function MoodboardMasonry({
    liked,
    excluded,
    canManage,
    busy,
    onAction,
    onPreview,
}: MoodboardMasonryProps) {
    const [showExcluded, setShowExcluded] = useState(false);

    return (
        <Card>
            <CardHeader>
                <div className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-2">
                    <div>
                        <CardTitle>Moodboard</CardTitle>
                        <CardDescription>
                            Liked designs from this evaluation. Pin references as “This is exactly it” or exclude
                            outliers from Create without altering the preference model.
                        </CardDescription>
                    </div>
                    {excluded.length > 0 && (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setShowExcluded((prev) => !prev)}
                        >
                            {showExcluded ? 'Hide excluded' : `Excluded (${excluded.length})`}
                        </Button>
                    )}
                </div>
            </CardHeader>
            <CardContent className="taste:flex taste:flex-col taste:gap-5">
                {liked.length === 0 ? (
                    <p className="taste:text-sm taste:text-muted-foreground">
                        No liked designs in the moodboard yet.
                    </p>
                ) : (
                    <div className="taste:columns-1 taste:gap-4 taste:sm:columns-2 taste:lg:columns-3">
                        {liked.map((card) => {
                            const previewImg = card.thumb_url ?? card.fold_url;

                            return (
                                <article
                                    key={card.design_id}
                                    className={`taste:mb-4 taste:break-inside-avoid taste:overflow-hidden taste:rounded-lg taste:border taste:bg-card ${
                                        card.pinned ? 'taste:border-primary taste:ring-1 taste:ring-primary' : 'taste:border-border'
                                    }`}
                                >
                                    <button
                                        type="button"
                                        onClick={() => onPreview(card)}
                                        className="taste:block taste:w-full taste:overflow-hidden taste:bg-muted taste:text-left"
                                        style={{ backgroundColor: card.bg_color }}
                                    >
                                        {previewImg ? (
                                            <img
                                                src={previewImg}
                                                alt={card.site_name}
                                                className="taste:h-auto taste:w-full taste:object-cover"
                                                loading="lazy"
                                            />
                                        ) : (
                                            <div className="taste:flex taste:h-36 taste:items-center taste:justify-center taste:text-xs taste:text-muted-foreground">
                                                No capture preview
                                            </div>
                                        )}
                                    </button>

                                    <div className="taste:flex taste:flex-col taste:gap-2 taste:p-3">
                                        <div className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-1.5">
                                            <span className="taste:truncate taste:text-sm taste:font-medium taste:text-foreground">
                                                {card.site_name}
                                            </span>
                                            <div className="taste:flex taste:items-center taste:gap-1">
                                                {card.verdict === 'super_like' && (
                                                    <Badge variant="success">
                                                        <Sparkles className="taste:mr-1 taste:size-3" />
                                                        Super like
                                                    </Badge>
                                                )}
                                                {card.pinned && <Badge variant="default">This is exactly it</Badge>}
                                            </div>
                                        </div>

                                        {card.headline_summary && (
                                            <p className="taste:text-xs taste:text-muted-foreground">
                                                {card.headline_summary}
                                            </p>
                                        )}

                                        {card.comment && (
                                            <p className="taste:rounded taste:bg-muted/50 taste:px-2 taste:py-1 taste:text-xs taste:text-foreground">
                                                “{card.comment}”
                                            </p>
                                        )}

                                        {canManage && (
                                            <div className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-2 taste:border-t taste:border-border taste:pt-2">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant={card.pinned ? 'default' : 'outline'}
                                                    disabled={busy}
                                                    onClick={() =>
                                                        onAction(card.design_id, card.pinned ? 'unpin' : 'pin')
                                                    }
                                                >
                                                    <Pin className="taste:mr-1.5 taste:size-3.5" />
                                                    {card.pinned ? 'Pinned' : 'This is exactly it'}
                                                </Button>

                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    disabled={busy}
                                                    onClick={() => onAction(card.design_id, 'exclude')}
                                                >
                                                    <EyeOff className="taste:mr-1.5 taste:size-3.5" />
                                                    Exclude
                                                </Button>
                                            </div>
                                        )}
                                    </div>
                                </article>
                            );
                        })}
                    </div>
                )}

                {showExcluded && excluded.length > 0 && (
                    <div className="taste:border-t taste:border-border taste:pt-4">
                        <h3 className="taste:mb-3 taste:text-sm taste:font-medium taste:text-muted-foreground">
                            Excluded references ({excluded.length})
                        </h3>
                        <div className="taste:flex taste:flex-wrap taste:gap-3">
                            {excluded.map((card) => (
                                <div
                                    key={card.design_id}
                                    className="taste:flex taste:items-center taste:gap-3 taste:rounded-md taste:border taste:border-border taste:bg-muted/20 taste:px-3 taste:py-2"
                                >
                                    <span className="taste:text-sm taste:text-muted-foreground">{card.site_name}</span>
                                    {canManage && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={busy}
                                            onClick={() => onAction(card.design_id, 'restore')}
                                        >
                                            <RotateCcw className="taste:mr-1.5 taste:size-3" />
                                            Restore
                                        </Button>
                                    )}
                                </div>
                            ))}
                        </div>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}
