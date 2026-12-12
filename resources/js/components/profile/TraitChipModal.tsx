import { useEffect, useState } from 'react';
import { Link } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { Badge, Button, Label } from '@imajiner/admin-sdk/ui';
import { ExternalLink, RotateCcw, X } from 'lucide-react';
import type { ClaimReviewKind, EvidenceDesign, TraitChip, TraitDirection } from '@/types/profile.ts';

interface TraitChipModalProps {
    chip: TraitChip | null;
    canManage: boolean;
    busy: boolean;
    onClose: () => void;
    onSaveOverride: (feature: string, direction: TraitDirection, strength?: number) => void;
    onResetOverride: (feature: string) => void;
    onPreviewEvidence: (design: EvidenceDesign) => void;
    onMarkClaim?: (chip: TraitChip, review: ClaimReviewKind) => void;
    onRefineTargeted?: (chip: TraitChip) => void;
}

const CLAIM_REVIEWS: Array<{ value: ClaimReviewKind; label: string }> = [
    { value: 'wrong', label: 'Wrong' },
    { value: 'depends', label: 'Depends on context' },
    { value: 'doesnt_matter', label: "Doesn't matter" },
];

export function TraitChipModal({
    chip,
    canManage,
    busy,
    onClose,
    onSaveOverride,
    onResetOverride,
    onPreviewEvidence,
    onMarkClaim,
    onRefineTargeted,
}: TraitChipModalProps) {
    const [direction, setDirection] = useState<TraitDirection>('like');
    const [selectedFeature, setSelectedFeature] = useState<string>('');
    const [weight, setWeight] = useState<number>(1.0);

    useEffect(() => {
        if (!chip) {
            return;
        }
        setDirection(chip.direction);
        setSelectedFeature(chip.feature);
        setWeight(chip.weight > 0 ? chip.weight : 1.0);
    }, [chip]);

    useEffect(() => {
        if (!chip) {
            return;
        }
        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                onClose();
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [chip, onClose]);

    if (!chip) {
        return null;
    }

    const strengthPct = Math.round(Math.min(1, weight / 2.0) * 100);
    const hasChoiceOptions = chip.kind === 'choice' && chip.options.length > 0 && chip.direction === 'neutral';

    const handleApply = () => {
        const featureToSave = selectedFeature || chip.feature;
        onSaveOverride(featureToSave, direction, direction === 'neutral' ? 0 : weight);
    };

    return (
        <div
            className="taste:fixed taste:inset-0 taste:z-50 taste:flex taste:items-center taste:justify-center taste:bg-black/55 taste:p-4 taste:backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
            aria-label={`${chip.attribute_label} details`}
            onClick={(event) => {
                if (event.target === event.currentTarget) {
                    onClose();
                }
            }}
        >
            <div className="taste:flex taste:max-h-[90vh] taste:w-full taste:max-w-2xl taste:flex-col taste:overflow-hidden taste:rounded-lg taste:border taste:border-border taste:bg-background taste:shadow-pop">
                <div className="taste:flex taste:items-start taste:justify-between taste:gap-3 taste:border-b taste:border-border taste:px-5 taste:py-4">
                    <div className="taste:min-w-0">
                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                            <h2 className="taste:text-base taste:font-semibold taste:text-foreground">
                                {chip.attribute_label}
                                {chip.value_label && chip.value_label !== 'Neutral' ? `: ${chip.value_label}` : ''}
                            </h2>
                            <Badge variant="outline">{chip.group}</Badge>
                            {chip.overridden && <Badge variant="warning">Overridden</Badge>}
                        </div>
                        <p className="taste:mt-1 taste:text-xs taste:text-muted-foreground">
                            Confidence {Math.round(chip.confidence * 100)}% ({chip.settled ? 'settled' : 'unclear'}) · Mean{' '}
                            {chip.mean.toFixed(2)} · Variance {chip.variance.toFixed(3)}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close"
                        className="taste:inline-flex taste:size-8 taste:shrink-0 taste:items-center taste:justify-center taste:rounded-md taste:text-muted-foreground taste:transition-colors hover:taste:bg-accent hover:taste:text-foreground"
                    >
                        <X className="taste:size-4" />
                    </button>
                </div>

                <div className="taste:flex taste:flex-col taste:gap-5 taste:overflow-y-auto taste:p-5">
                    {chip.why && (
                        <div className="taste:rounded-md taste:border taste:border-border taste:bg-muted/30 taste:p-3">
                            <p className="taste:text-xs taste:font-medium taste:text-muted-foreground">Reasoning</p>
                            <p className="taste:mt-1 taste:text-sm taste:text-foreground">{chip.why}</p>
                        </div>
                    )}

                    {(chip.supporting_design || chip.contradicting_design) && (
                        <div className="taste:grid taste:grid-cols-1 taste:gap-2 taste:sm:grid-cols-2" data-testid="claim-evidence-pair">
                            {chip.supporting_design && (
                                <button
                                    type="button"
                                    onClick={() => onPreviewEvidence(chip.supporting_design!)}
                                    className="taste:rounded-md taste:border taste:border-emerald-600/30 taste:bg-emerald-50/60 taste:p-2.5 taste:text-left dark:taste:bg-emerald-950/30"
                                >
                                    <span className="taste:text-[11px] taste:font-medium taste:text-emerald-800 dark:taste:text-emerald-200">
                                        Supporting example
                                    </span>
                                    <span className="taste:mt-0.5 taste:block taste:truncate taste:text-sm taste:font-medium taste:text-foreground">
                                        {chip.supporting_design.site_name}
                                    </span>
                                    <span className="taste:text-xs taste:text-muted-foreground">
                                        You {chip.supporting_design.verdict.replace('_', ' ')} this design
                                    </span>
                                </button>
                            )}
                            {chip.contradicting_design && (
                                <button
                                    type="button"
                                    onClick={() => onPreviewEvidence(chip.contradicting_design!)}
                                    className="taste:rounded-md taste:border taste:border-rose-600/30 taste:bg-rose-50/60 taste:p-2.5 taste:text-left dark:taste:bg-rose-950/30"
                                >
                                    <span className="taste:text-[11px] taste:font-medium taste:text-rose-800 dark:taste:text-rose-200">
                                        Contradicting example
                                    </span>
                                    <span className="taste:mt-0.5 taste:block taste:truncate taste:text-sm taste:font-medium taste:text-foreground">
                                        {chip.contradicting_design.site_name}
                                    </span>
                                    <span className="taste:text-xs taste:text-muted-foreground">
                                        You {chip.contradicting_design.verdict.replace('_', ' ')} this design
                                    </span>
                                </button>
                            )}
                        </div>
                    )}

                    {canManage && onMarkClaim && (
                        <div className="taste:rounded-md taste:border taste:border-border taste:p-3" data-testid="claim-review">
                            <div className="taste:flex taste:items-center taste:justify-between taste:gap-2">
                                <p className="taste:text-xs taste:font-medium taste:text-muted-foreground">
                                    Is this claim right?
                                </p>
                                {chip.claim_review && <Badge variant="warning">Marked: {chip.claim_review}</Badge>}
                            </div>
                            <div className="taste:mt-2 taste:flex taste:flex-wrap taste:gap-1.5">
                                {CLAIM_REVIEWS.map((review) => (
                                    <Button
                                        key={review.value}
                                        type="button"
                                        size="sm"
                                        variant={chip.claim_review === review.value ? 'default' : 'outline'}
                                        disabled={busy}
                                        onClick={() => onMarkClaim(chip, review.value)}
                                        data-testid={`claim-review-${review.value}`}
                                    >
                                        {review.label}
                                    </Button>
                                ))}
                                {onRefineTargeted && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        disabled={busy}
                                        onClick={() => onRefineTargeted(chip)}
                                        data-testid="claim-targeted-round"
                                    >
                                        Show contrasting cards
                                    </Button>
                                )}
                            </div>
                        </div>
                    )}

                    {canManage && (
                        <div className="taste:flex taste:flex-col taste:gap-4 taste:rounded-md taste:border taste:border-border taste:p-4">
                            <div className="taste:flex taste:flex-col taste:gap-2">
                                <Label>Preference column</Label>
                                <div className="taste:flex taste:flex-wrap taste:gap-2">
                                    {(['like', 'neutral', 'dislike'] as const).map((col) => (
                                        <Button
                                            key={col}
                                            type="button"
                                            size="sm"
                                            variant={direction === col ? 'default' : 'outline'}
                                            disabled={busy}
                                            onClick={() => setDirection(col)}
                                        >
                                            {col === 'like' ? 'Like' : col === 'neutral' ? 'Neutral' : 'Dislike'}
                                        </Button>
                                    ))}
                                </div>
                            </div>

                            {hasChoiceOptions && direction !== 'neutral' && (
                                <div className="taste:flex taste:flex-col taste:gap-2">
                                    <Label htmlFor="chip-choice-option">Option</Label>
                                    <select
                                        id="chip-choice-option"
                                        value={selectedFeature}
                                        onChange={(e) => setSelectedFeature(e.target.value)}
                                        className="taste:h-9 taste:rounded-md taste:border taste:border-input taste:bg-background taste:px-3 taste:text-sm"
                                    >
                                        {chip.options.map((opt) => (
                                            <option key={opt.feature} value={opt.feature}>
                                                {opt.label} (mean {opt.mean.toFixed(2)})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            {direction !== 'neutral' && (
                                <div className="taste:flex taste:flex-col taste:gap-2">
                                    <div className="taste:flex taste:items-center taste:justify-between">
                                        <Label htmlFor="chip-strength-slider">Strength (|weight|)</Label>
                                        <span className="taste:text-xs taste:font-medium taste:text-foreground">
                                            {weight.toFixed(1)} ({strengthPct}%)
                                        </span>
                                    </div>
                                    <input
                                        id="chip-strength-slider"
                                        type="range"
                                        min={0.2}
                                        max={2.0}
                                        step={0.1}
                                        value={weight}
                                        disabled={busy}
                                        onChange={(e) => setWeight(parseFloat(e.target.value))}
                                        className="taste:w-full taste:accent-primary"
                                    />
                                    <div className="taste:flex taste:justify-between taste:text-[11px] taste:text-muted-foreground">
                                        <span>Mild (0.2)</span>
                                        <span>Default (1.0)</span>
                                        <span>Strong (2.0)</span>
                                    </div>
                                </div>
                            )}

                            <div className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-2 taste:pt-1">
                                {chip.overridden ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        disabled={busy}
                                        onClick={() => onResetOverride(chip.feature)}
                                    >
                                        <RotateCcw className="taste:mr-1.5 taste:size-3.5" />
                                        Reset override
                                    </Button>
                                ) : (
                                    <span />
                                )}
                                <Button type="button" size="sm" disabled={busy} onClick={handleApply}>
                                    {busy ? 'Saving…' : 'Apply override'}
                                </Button>
                            </div>
                        </div>
                    )}

                    <div className="taste:flex taste:flex-col taste:gap-3">
                        <div className="taste:flex taste:items-center taste:justify-between">
                            <h3 className="taste:text-sm taste:font-medium taste:text-foreground">
                                Evidence designs ({chip.evidence_designs.length})
                            </h3>
                        </div>

                        {chip.evidence_designs.length === 0 ? (
                            <p className="taste:text-xs taste:text-muted-foreground">
                                No matching swipe evidence recorded for this trait in the current session.
                            </p>
                        ) : (
                            <div className="taste:flex taste:flex-col taste:gap-2">
                                {chip.evidence_designs.map((design) => {
                                    const img = design.thumb_url ?? design.fold_url;
                                    return (
                                        <div
                                            key={design.design_id}
                                            className="taste:flex taste:items-start taste:gap-3 taste:rounded-md taste:border taste:border-border taste:p-2.5"
                                        >
                                            <button
                                                type="button"
                                                onClick={() => onPreviewEvidence(design)}
                                                className="taste:h-16 taste:w-24 taste:shrink-0 taste:overflow-hidden taste:rounded taste:border taste:border-border taste:bg-muted"
                                                style={{ backgroundColor: design.bg_color }}
                                            >
                                                {img ? (
                                                    <img
                                                        src={img}
                                                        alt={design.site_name}
                                                        className="taste:h-full taste:w-full taste:object-cover taste:object-top"
                                                    />
                                                ) : null}
                                            </button>

                                            <div className="taste:min-w-0 taste:flex-1">
                                                <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-1.5">
                                                    <span className="taste:truncate taste:text-sm taste:font-medium taste:text-foreground">
                                                        {design.site_name}
                                                    </span>
                                                    <Badge variant={design.verdict === 'dislike' ? 'secondary' : 'success'}>
                                                        {design.verdict === 'super_like'
                                                            ? 'Super like'
                                                            : design.verdict === 'like'
                                                              ? 'Like'
                                                              : 'Dislike'}
                                                    </Badge>
                                                    {design.writer_cited && <Badge variant="outline">Writer cited</Badge>}
                                                </div>
                                                {design.chips.length > 0 && (
                                                    <p className="taste:mt-1 taste:text-xs taste:text-muted-foreground">
                                                        Chips: {design.chips.join(', ')}
                                                    </p>
                                                )}
                                                {design.comment && (
                                                    <p className="taste:mt-1 taste:text-xs taste:text-foreground/90">
                                                        “{design.comment}”
                                                    </p>
                                                )}
                                            </div>

                                            <Link
                                                href={adminUrl(`taste/library/designs/${design.design_id}`)}
                                                aria-label={`Open ${design.site_name} in library`}
                                                className="taste:inline-flex taste:size-7 taste:shrink-0 taste:items-center taste:justify-center taste:rounded taste:text-muted-foreground hover:taste:bg-muted hover:taste:text-foreground"
                                            >
                                                <ExternalLink className="taste:size-3.5" />
                                            </Link>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
