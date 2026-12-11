import { type DragEvent, useState } from 'react';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import { GripVertical } from 'lucide-react';
import type { TraitChip, TraitDirection } from '@/types/profile.ts';

interface TasteColumnsBoardProps {
    columns: {
        like: TraitChip[];
        neutral: TraitChip[];
        dislike: TraitChip[];
    };
    canManage: boolean;
    busy: boolean;
    onMoveChip: (chip: TraitChip, targetDirection: TraitDirection) => void;
    onSelectChip: (chip: TraitChip) => void;
}

const COLUMN_META: Array<{
    key: TraitDirection;
    title: string;
    subtitle: string;
    accentClass: string;
}> = [
    {
        key: 'like',
        title: 'Like',
        subtitle: 'Signals to lean into across typography, layout, colour, and mood.',
        accentClass: 'taste:border-emerald-500/40',
    },
    {
        key: 'neutral',
        title: 'Neutral',
        subtitle: 'Dimensions that did not strongly pull either way.',
        accentClass: 'taste:border-border',
    },
    {
        key: 'dislike',
        title: 'Dislike',
        subtitle: 'Patterns to avoid and turn into Create bans.',
        accentClass: 'taste:border-rose-500/40',
    },
];

export function TasteColumnsBoard({
    columns,
    canManage,
    busy,
    onMoveChip,
    onSelectChip,
}: TasteColumnsBoardProps) {
    const [draggingChip, setDraggingChip] = useState<TraitChip | null>(null);
    const [dropTarget, setDropTarget] = useState<TraitDirection | null>(null);

    const handleDragStart = (event: DragEvent<HTMLButtonElement>, chip: TraitChip) => {
        if (!canManage || busy) {
            event.preventDefault();
            return;
        }
        setDraggingChip(chip);
        event.dataTransfer.setData('text/plain', chip.feature);
        event.dataTransfer.effectAllowed = 'move';
    };

    const handleDragOver = (event: DragEvent<HTMLDivElement>, column: TraitDirection) => {
        if (!canManage || !draggingChip) {
            return;
        }
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        if (dropTarget !== column) {
            setDropTarget(column);
        }
    };

    const handleDrop = (event: DragEvent<HTMLDivElement>, column: TraitDirection) => {
        event.preventDefault();
        const chip = draggingChip;
        setDraggingChip(null);
        setDropTarget(null);

        if (!canManage || busy || !chip || chip.direction === column) {
            return;
        }

        onMoveChip(chip, column);
    };

    return (
        <div className="taste:grid taste:grid-cols-1 taste:gap-4 taste:lg:grid-cols-3">
            {COLUMN_META.map((col) => {
                const chips = columns[col.key];
                const isDropOver = dropTarget === col.key && draggingChip?.direction !== col.key;

                return (
                    <div
                        key={col.key}
                        onDragOver={(e: DragEvent<HTMLDivElement>) => handleDragOver(e, col.key)}
                        onDragLeave={() => {
                            if (dropTarget === col.key) {
                                setDropTarget(null);
                            }
                        }}
                        onDrop={(e: DragEvent<HTMLDivElement>) => handleDrop(e, col.key)}
                    >
                        <Card
                            className={`taste:h-full taste:transition-colors ${col.accentClass} ${
                                isDropOver ? 'taste:ring-2 taste:ring-primary taste:bg-accent-tint' : ''
                            }`}
                        >
                        <CardHeader className="taste:pb-3">
                            <div className="taste:flex taste:items-center taste:justify-between">
                                <CardTitle className="taste:text-base">{col.title}</CardTitle>
                                <span className="taste:text-xs taste:font-medium taste:text-muted-foreground">
                                    {chips.length}
                                </span>
                            </div>
                            <CardDescription className="taste:text-xs">{col.subtitle}</CardDescription>
                        </CardHeader>
                        <CardContent className="taste:flex taste:flex-col taste:gap-2">
                            {chips.length === 0 ? (
                                <div className="taste:rounded-md taste:border taste:border-dashed taste:border-border taste:px-3 taste:py-6 taste:text-center taste:text-xs taste:text-muted-foreground">
                                    {canManage ? `Drag a trait here to mark it ${col.title.toLowerCase()}.` : 'No traits in this column.'}
                                </div>
                            ) : (
                                chips.map((chip) => {
                                    const barWidth = Math.max(8, Math.round(chip.strength * 100));

                                    return (
                                        <button
                                            key={chip.id}
                                            type="button"
                                            draggable={canManage && !busy}
                                            onDragStart={(e) => handleDragStart(e, chip)}
                                            onDragEnd={() => {
                                                setDraggingChip(null);
                                                setDropTarget(null);
                                            }}
                                            onClick={() => onSelectChip(chip)}
                                            className="taste:group taste:flex taste:w-full taste:flex-col taste:gap-1.5 taste:rounded-md taste:border taste:border-border taste:bg-card taste:px-3 taste:py-2.5 taste:text-left taste:transition-colors hover:taste:border-primary/60 hover:taste:bg-muted/40"
                                        >
                                            <div className="taste:flex taste:items-center taste:justify-between taste:gap-2">
                                                <div className="taste:flex taste:min-w-0 taste:items-center taste:gap-2">
                                                    {canManage && (
                                                        <GripVertical className="taste:size-3.5 taste:shrink-0 taste:text-muted-foreground/60" />
                                                    )}
                                                    <span
                                                        title={
                                                            chip.settled
                                                                ? `Settled (${Math.round(chip.confidence * 100)}% confidence)`
                                                                : `Unclear (${Math.round(chip.confidence * 100)}% confidence)`
                                                        }
                                                        aria-label={chip.settled ? 'Settled confidence' : 'Unclear confidence'}
                                                        className={`taste:inline-block taste:size-2.5 taste:shrink-0 taste:rounded-full ${
                                                            chip.settled
                                                                ? 'taste:bg-foreground'
                                                                : 'taste:border-2 taste:border-muted-foreground taste:bg-transparent'
                                                        }`}
                                                    />
                                                    <span className="taste:truncate taste:text-sm taste:font-medium taste:text-foreground">
                                                        {chip.attribute_label}
                                                        {chip.value_label && chip.value_label !== 'Neutral'
                                                            ? `: ${chip.value_label}`
                                                            : ''}
                                                    </span>
                                                </div>

                                                <div className="taste:flex taste:shrink-0 taste:items-center taste:gap-1.5">
                                                    {chip.overridden && (
                                                        <span className="taste:rounded taste:bg-amber-500/15 taste:px-1.5 taste:py-0.5 taste:text-[10px] taste:font-medium taste:text-amber-700 dark:taste:text-amber-300">
                                                            Edited
                                                        </span>
                                                    )}
                                                    <span className="taste:text-[11px] taste:text-muted-foreground">
                                                        {chip.group}
                                                    </span>
                                                </div>
                                            </div>

                                            {col.key !== 'neutral' && (
                                                <div className="taste:flex taste:items-center taste:gap-2">
                                                    <div className="taste:h-1.5 taste:flex-1 taste:overflow-hidden taste:rounded-full taste:bg-muted">
                                                        <div
                                                            className={`taste:h-full taste:rounded-full ${
                                                                col.key === 'like'
                                                                    ? 'taste:bg-emerald-600 dark:taste:bg-emerald-400'
                                                                    : 'taste:bg-rose-600 dark:taste:bg-rose-400'
                                                            }`}
                                                            style={{ width: `${barWidth}%` }}
                                                        />
                                                    </div>
                                                    <span className="taste:w-9 taste:text-right taste:text-[11px] taste:tabular-nums taste:text-muted-foreground">
                                                        {Math.round(chip.strength * 100)}%
                                                    </span>
                                                </div>
                                            )}
                                        </button>
                                    );
                                })
                            )}
                        </CardContent>
                    </Card>
                    </div>
                );
            })}
        </div>
    );
}
