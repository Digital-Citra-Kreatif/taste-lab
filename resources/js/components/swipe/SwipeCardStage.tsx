import { Maximize2 } from 'lucide-react';
import { type PointerEvent, useEffect, useMemo, useRef, useState } from 'react';
import { blurhashToDataUrl } from '@/lib/blurhash.ts';
import type { SwipeCard, SwipeVerdict } from '@/types/swipe.ts';

interface SwipeCardStageProps {
    card: SwipeCard;
    resolvedFoldUrl?: string | null;
    disabled: boolean;
    onVerdict: (verdict: SwipeVerdict) => void;
    onExpand: () => void;
}

interface DragState {
    active: boolean;
    dx: number;
    dy: number;
}

const VERDICT_LABELS: Record<SwipeVerdict, { label: string; toneClass: string }> = {
    like: {
        label: 'Like',
        toneClass: 'taste:border-emerald-600/70 taste:bg-emerald-50/95 taste:text-emerald-900 dark:taste:bg-emerald-950/90 dark:taste:text-emerald-100',
    },
    super_like: {
        label: 'Super like',
        toneClass: 'taste:border-amber-600/70 taste:bg-amber-50/95 taste:text-amber-900 dark:taste:bg-amber-950/90 dark:taste:text-amber-100',
    },
    dislike: {
        label: 'Dislike',
        toneClass: 'taste:border-rose-600/70 taste:bg-rose-50/95 taste:text-rose-900 dark:taste:bg-rose-950/90 dark:taste:text-rose-100',
    },
    skip: {
        label: 'Skip',
        toneClass: 'taste:border-border taste:bg-card/95 taste:text-foreground',
    },
};

export function SwipeCardStage({ card, resolvedFoldUrl, disabled, onVerdict, onExpand }: SwipeCardStageProps) {
    const containerRef = useRef<HTMLDivElement | null>(null);
    const pointerRef = useRef<{
        id: number;
        startX: number;
        startY: number;
        startTime: number;
        hasMoved: boolean;
    } | null>(null);

    const [drag, setDrag] = useState<DragState>({ active: false, dx: 0, dy: 0 });
    const [exitingVerdict, setExitingVerdict] = useState<SwipeVerdict | null>(null);
    const [loadedUrl, setLoadedUrl] = useState<string | null>(null);
    const [failedUrl, setFailedUrl] = useState<string | null>(null);

    useEffect(() => {
        setDrag({ active: false, dx: 0, dy: 0 });
        setExitingVerdict(null);
        setFailedUrl(null);
        pointerRef.current = null;
    }, [card.design_id]);

    const blurUrl = useMemo(() => blurhashToDataUrl(card.blurhash), [card.blurhash]);

    const foldUrl = resolvedFoldUrl !== undefined ? resolvedFoldUrl : card.fold_url;
    const imageLoaded = foldUrl !== null && loadedUrl === foldUrl;
    const imageFailed = foldUrl !== null && failedUrl === foldUrl;

    const previewVerdict = useMemo((): { verdict: SwipeVerdict; ratio: number } | null => {
        if (!drag.active) {
            return null;
        }
        const width = containerRef.current?.clientWidth ?? 360;
        const thresholdX = Math.max(76, Math.min(130, width * 0.26));
        const thresholdY = 78;

        if (Math.abs(drag.dx) >= Math.abs(drag.dy)) {
            if (Math.abs(drag.dx) < 18) {
                return null;
            }
            return {
                verdict: drag.dx > 0 ? 'like' : 'dislike',
                ratio: Math.min(1, Math.abs(drag.dx) / thresholdX),
            };
        }

        if (Math.abs(drag.dy) < 18) {
            return null;
        }

        return {
            verdict: drag.dy < 0 ? 'super_like' : 'skip',
            ratio: Math.min(1, Math.abs(drag.dy) / thresholdY),
        };
    }, [drag]);

    const commitAnimatedVerdict = (verdict: SwipeVerdict) => {
        const reducedMotion =
            typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        if (reducedMotion) {
            onVerdict(verdict);
            return;
        }

        setExitingVerdict(verdict);
        window.setTimeout(() => {
            onVerdict(verdict);
        }, 150);
    };

    const handlePointerDown = (event: PointerEvent<HTMLDivElement>) => {
        if (disabled || exitingVerdict !== null) {
            return;
        }
        if (event.button !== 0 && event.pointerType === 'mouse') {
            return;
        }
        if ((event.target as HTMLElement | null)?.closest('button')) {
            return;
        }

        pointerRef.current = {
            id: event.pointerId,
            startX: event.clientX,
            startY: event.clientY,
            startTime: performance.now(),
            hasMoved: false,
        };
    };

    const handlePointerMove = (event: PointerEvent<HTMLDivElement>) => {
        const state = pointerRef.current;
        if (!state || state.id !== event.pointerId) {
            return;
        }

        const dx = event.clientX - state.startX;
        const dy = event.clientY - state.startY;
        const distance = Math.hypot(dx, dy);

        if (!state.hasMoved && distance > 8) {
            state.hasMoved = true;
            try {
                event.currentTarget.setPointerCapture(event.pointerId);
            } catch {
                // Pointer capture may fail in synthetic pointer tests; drag continues cleanly.
            }
        }

        if (state.hasMoved) {
            setDrag({ active: true, dx, dy });
        }
    };

    const handlePointerUp = (event: PointerEvent<HTMLDivElement>) => {
        const state = pointerRef.current;
        if (!state || state.id !== event.pointerId) {
            return;
        }

        pointerRef.current = null;

        try {
            if (event.currentTarget.hasPointerCapture(event.pointerId)) {
                event.currentTarget.releasePointerCapture(event.pointerId);
            }
        } catch {
            // Ignore capture release errors.
        }

        if (!state.hasMoved) {
            setDrag({ active: false, dx: 0, dy: 0 });
            onExpand();
            return;
        }

        const dx = event.clientX - state.startX;
        const dy = event.clientY - state.startY;
        const elapsed = Math.max(16, performance.now() - state.startTime);
        const vx = Math.abs(dx) / elapsed;
        const vy = Math.abs(dy) / elapsed;

        const width = containerRef.current?.clientWidth ?? 360;
        const thresholdX = Math.max(76, Math.min(130, width * 0.26));
        const thresholdY = 78;

        if (Math.abs(dx) >= Math.abs(dy)) {
            const passed = Math.abs(dx) >= thresholdX || (Math.abs(dx) >= 48 && vx >= 0.45);
            if (passed) {
                setDrag({ active: false, dx: 0, dy: 0 });
                commitAnimatedVerdict(dx > 0 ? 'like' : 'dislike');
                return;
            }
        } else {
            const passed = Math.abs(dy) >= thresholdY || (Math.abs(dy) >= 44 && vy >= 0.45);
            if (passed) {
                setDrag({ active: false, dx: 0, dy: 0 });
                commitAnimatedVerdict(dy < 0 ? 'super_like' : 'skip');
                return;
            }
        }

        setDrag({ active: false, dx: 0, dy: 0 });
    };

    const handlePointerCancel = () => {
        pointerRef.current = null;
        setDrag({ active: false, dx: 0, dy: 0 });
    };

    const transformStyle = useMemo(() => {
        if (exitingVerdict === 'like') {
            return {
                transform: 'translate3d(420px, -24px, 0) rotate(12deg)',
                opacity: 0,
                transition: 'transform 160ms cubic-bezier(0.22, 1, 0.36, 1), opacity 150ms ease-out',
            };
        }
        if (exitingVerdict === 'dislike') {
            return {
                transform: 'translate3d(-420px, -24px, 0) rotate(-12deg)',
                opacity: 0,
                transition: 'transform 160ms cubic-bezier(0.22, 1, 0.36, 1), opacity 150ms ease-out',
            };
        }
        if (exitingVerdict === 'super_like') {
            return {
                transform: 'translate3d(0, -340px, 0) scale(0.96)',
                opacity: 0,
                transition: 'transform 160ms cubic-bezier(0.22, 1, 0.36, 1), opacity 150ms ease-out',
            };
        }
        if (exitingVerdict === 'skip') {
            return {
                transform: 'translate3d(0, 320px, 0) scale(0.96)',
                opacity: 0,
                transition: 'transform 160ms cubic-bezier(0.22, 1, 0.36, 1), opacity 150ms ease-out',
            };
        }

        if (drag.active) {
            const isHorizontal = Math.abs(drag.dx) >= Math.abs(drag.dy);
            const tx = isHorizontal ? drag.dx : drag.dx * 0.35;
            const ty = isHorizontal ? drag.dy * 0.35 : drag.dy;
            const rot = isHorizontal ? Math.max(-14, Math.min(14, drag.dx * 0.04)) : 0;

            return {
                transform: `translate3d(${tx}px, ${ty}px, 0) rotate(${rot}deg)`,
                transition: 'none',
            };
        }

        return {
            transform: 'translate3d(0, 0, 0) rotate(0deg)',
            transition: 'transform 340ms var(--ease-spring, cubic-bezier(0.34, 1.56, 0.64, 1))',
        };
    }, [drag, exitingVerdict]);

    const activeStamp = exitingVerdict
        ? { verdict: exitingVerdict, ratio: 1 }
        : previewVerdict;

    return (
        <div
            ref={containerRef}
            className="taste:relative taste:flex taste:w-full taste:max-w-4xl taste:flex-1 taste:items-center taste:justify-center taste:overflow-hidden taste:select-none"
        >
            <div
                onPointerDown={handlePointerDown}
                onPointerMove={handlePointerMove}
                onPointerUp={handlePointerUp}
                onPointerCancel={handlePointerCancel}
                style={{ ...transformStyle, touchAction: 'none' }}
                className="taste:group taste:relative taste:flex taste:aspect-[16/10] taste:max-h-full taste:w-full taste:cursor-grab taste:items-center taste:justify-center taste:overflow-hidden taste:rounded-lg taste:border taste:border-border taste:bg-card taste:shadow-card active:taste:cursor-grabbing"
                data-testid="swipe-card"
            >
                {blurUrl && (!imageLoaded || imageFailed) && (
                    <img
                        src={blurUrl}
                        alt=""
                        aria-hidden="true"
                        className="taste:absolute taste:inset-0 taste:h-full taste:w-full taste:object-cover taste:blur-md taste:scale-105"
                    />
                )}

                {foldUrl && !imageFailed ? (
                    <img
                        src={foldUrl}
                        alt="Website fold screenshot"
                        draggable={false}
                        onLoad={() => setLoadedUrl(foldUrl)}
                        onError={() => setFailedUrl(foldUrl)}
                        className={`taste:relative taste:z-10 taste:h-full taste:w-full taste:object-contain taste:transition-opacity taste:duration-150 ${
                            imageLoaded || !blurUrl ? 'taste:opacity-100' : 'taste:opacity-0'
                        }`}
                    />
                ) : (
                    <div className="taste:relative taste:z-10 taste:flex taste:max-w-md taste:flex-col taste:items-center taste:gap-2 taste:p-6 taste:text-center">
                        <p className="taste:text-sm taste:font-medium taste:text-foreground">
                            Fold screenshot unavailable
                        </p>
                        <p className="taste:text-xs taste:text-muted-foreground">
                            {card.headline_summary ?? 'Tap expand to inspect details or record a verdict.'}
                        </p>
                    </div>
                )}

                {activeStamp && (
                    <div
                        style={{ opacity: Math.max(0.25, activeStamp.ratio) }}
                        className={`taste:pointer-events-none taste:absolute taste:top-4 taste:left-4 taste:z-20 taste:rounded-md taste:border taste:px-3 taste:py-1.5 taste:text-xs taste:font-semibold taste:tracking-wide taste:uppercase taste:shadow-sm ${
                            VERDICT_LABELS[activeStamp.verdict].toneClass
                        }`}
                    >
                        {VERDICT_LABELS[activeStamp.verdict].label}
                    </div>
                )}

                <button
                    type="button"
                    onClick={onExpand}
                    aria-label="Expand full page preview"
                    className="taste:absolute taste:right-3 taste:bottom-3 taste:z-20 taste:inline-flex taste:items-center taste:gap-1.5 taste:rounded-md taste:border taste:border-border/80 taste:bg-background/90 taste:px-2.5 taste:py-1.5 taste:text-xs taste:font-medium taste:text-foreground taste:shadow-sm taste:backdrop-blur-xs taste:transition-colors hover:taste:bg-background"
                    data-testid="expand-button"
                >
                    <Maximize2 className="taste:size-3.5" />
                    <span>Expand</span>
                    <kbd className="taste:hidden taste:rounded taste:border taste:border-border taste:px-1 taste:font-mono taste:text-[10px] taste:text-muted-foreground taste:sm:inline">
                        Space
                    </kbd>
                </button>
            </div>
        </div>
    );
}
