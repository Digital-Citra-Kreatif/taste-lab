import { Badge, Button, Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import { SlidersHorizontal } from 'lucide-react';
import type { TraitDirection, UnclearItem } from '@/types/profile.ts';

interface UnclearPanelProps {
    items: UnclearItem[];
    canRefine: boolean;
    canManage: boolean;
    busy: boolean;
    onRefineAll: () => void;
    onRefineAttribute: (attribute: string) => void;
    onQuickOverride: (item: UnclearItem, direction: TraitDirection) => void;
}

export function UnclearPanel({
    items,
    canRefine,
    canManage,
    busy,
    onRefineAll,
    onRefineAttribute,
    onQuickOverride,
}: UnclearPanelProps) {
    if (items.length === 0) {
        return null;
    }

    return (
        <Card>
            <CardHeader className="taste:flex taste:flex-row taste:flex-wrap taste:items-center taste:justify-between taste:gap-3">
                <div>
                    <CardTitle className="taste:text-base">Unclear attributes ({items.length})</CardTitle>
                    <CardDescription>
                        Attributes with mixed or insufficient signal. Refine them with targeted swipes or set a
                        manual override.
                    </CardDescription>
                </div>
                {canManage && canRefine && (
                    <Button type="button" size="sm" variant="outline" disabled={busy} onClick={onRefineAll}>
                        <SlidersHorizontal className="taste:mr-1.5 taste:size-3.5" />
                        Refine these
                    </Button>
                )}
            </CardHeader>
            <CardContent className="taste:flex taste:flex-col taste:gap-2">
                {items.map((item) => (
                    <div
                        key={item.attribute}
                        className="taste:flex taste:flex-col taste:justify-between taste:gap-2 taste:rounded-md taste:border taste:border-border taste:px-3 taste:py-2.5 taste:sm:flex-row taste:sm:items-center"
                    >
                        <div className="taste:min-w-0">
                            <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                                <span className="taste:inline-block taste:size-2.5 taste:rounded-full taste:border-2 taste:border-muted-foreground" />
                                <span className="taste:text-sm taste:font-medium taste:text-foreground">
                                    {item.attribute_label}
                                </span>
                                <Badge variant="outline">{item.group}</Badge>
                                {item.core && <Badge variant="secondary">Core</Badge>}
                                <span className="taste:text-xs taste:text-muted-foreground">
                                    {Math.round(item.confidence * 100)}% confidence
                                </span>
                            </div>
                            <p className="taste:mt-1 taste:text-xs taste:text-muted-foreground">{item.note}</p>
                        </div>

                        {canManage && (
                            <div className="taste:flex taste:shrink-0 taste:flex-wrap taste:items-center taste:gap-1.5">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    disabled={busy}
                                    onClick={() => onQuickOverride(item, 'like')}
                                >
                                    Like
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    disabled={busy}
                                    onClick={() => onQuickOverride(item, 'neutral')}
                                >
                                    Neutral
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    disabled={busy}
                                    onClick={() => onQuickOverride(item, 'dislike')}
                                >
                                    Dislike
                                </Button>
                                {canRefine && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() => onRefineAttribute(item.attribute)}
                                    >
                                        Refine
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                ))}
            </CardContent>
        </Card>
    );
}
