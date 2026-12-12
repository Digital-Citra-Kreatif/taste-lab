import { Head, Link } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { Button, Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import {
    AlertTriangle,
    ArrowDown,
    ArrowLeft,
    ArrowRight,
    ArrowUp,
    Check,
    MessageSquare,
    RefreshCw,
    Sparkles,
    Tag,
    Undo2,
    X,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ConvergedView } from '@/components/swipe/ConvergedView.tsx';
import { ExpandDesignFlyout } from '@/components/swipe/ExpandDesignFlyout.tsx';
import { RoundBreakView } from '@/components/swipe/RoundBreakView.tsx';
import { SwipeCardStage } from '@/components/swipe/SwipeCardStage.tsx';
import { ApiRequestError, fetchJson } from '@/lib/fetchJson.ts';
import type {
    FinishSessionResponse,
    RecordSwipePayload,
    RecordSwipeResponse,
    SwipeCard,
    SwipeConfidenceInfo,
    SwipeNextResponse,
    SwipePageProps,
    SwipeRoundInfo,
    SwipeSummary,
    SwipeVerdict,
    SwipeWhyChipKey,
    UndoSwipeResponse,
} from '@/types/swipe.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

interface StagedSwipe {
    card: SwipeCard;
    payload: RecordSwipePayload;
    previousRound: SwipeRoundInfo;
    previousConfidence: SwipeConfidenceInfo;
    previousCanFinish: boolean;
}

interface FailedSwipeItem {
    id: string;
    payload: RecordSwipePayload;
    error: string;
}

const VERDICT_PAST_TENSE: Record<SwipeVerdict, string> = {
    like: 'Liked',
    super_like: 'Super liked',
    dislike: 'Disliked',
    skip: 'Skipped',
};

function sleep(ms: number): Promise<void> {
    return new Promise((resolve) => window.setTimeout(resolve, ms));
}

function SwipePage({
    project,
    session,
    initialState,
    whyChips,
    profileUrl,
    evaluationUrl,
}: SwipePageProps) {
    const [sessionStatus, setSessionStatus] = useState<'running' | 'concluded' | 'archived'>(
        initialState?.session_status ?? session?.status ?? 'running',
    );
    const [roundInfo, setRoundInfo] = useState<SwipeRoundInfo>(
        initialState?.round ?? {
            round: 0,
            position: 0,
            round_size: 0,
            remaining_in_round: 0,
            round_complete: false,
            total_swipes: 0,
            min_swipes: 30,
            max_swipes: 80,
        },
    );
    const [confidence, setConfidence] = useState<SwipeConfidenceInfo>(
        initialState?.confidence ?? {
            confidence: 0,
            percent: 0,
            estimated_remaining: 30,
            settled_groups: 0,
            total_core_groups: 8,
            rolling_accuracy: null,
            converged: false,
            reached_cap: false,
            mixed_taste: false,
        },
    );
    const [canFinish, setCanFinish] = useState<boolean>(initialState?.can_finish ?? false);
    const [canUndo, setCanUndo] = useState<boolean>(initialState?.can_undo ?? false);
    const [hideSource] = useState<boolean>(initialState?.hide_source ?? true);
    const [emptyLibrary, setEmptyLibrary] = useState<boolean>(initialState?.empty_library ?? false);
    const [exhaustedLibrary, setExhaustedLibrary] = useState<boolean>(initialState?.exhausted_library ?? false);
    const [roundSummary, setRoundSummary] = useState<SwipeSummary | null>(initialState?.round_summary ?? null);
    const [loadingSummary, setLoadingSummary] = useState<boolean>(false);

    const [cardQueue, setCardQueue] = useState<SwipeCard[]>(() => {
        if (!initialState?.card) {
            return [];
        }
        return [initialState.card, ...(initialState.prefetch ?? [])];
    });

    const [expandOpen, setExpandOpen] = useState<boolean>(false);
    const [commentOpen, setCommentOpen] = useState<boolean>(false);
    const [chipsDrawerOpen, setChipsDrawerOpen] = useState<boolean>(false);
    const [draftChips, setDraftChips] = useState<SwipeWhyChipKey[]>([]);
    const [draftComment, setDraftComment] = useState<string>('');

    const [stagedSwipe, setStagedSwipe] = useState<StagedSwipe | null>(null);
    const [whyBannerOpen, setWhyBannerOpen] = useState<boolean>(false);
    const [whyBannerPaused, setWhyBannerPaused] = useState<boolean>(false);

    const [inFlightCount, setInFlightCount] = useState<number>(0);
    const [failedSwipes, setFailedSwipes] = useState<FailedSwipeItem[]>([]);
    const [undoBusy, setUndoBusy] = useState<boolean>(false);
    const [finishBusy, setFinishBusy] = useState<boolean>(false);
    const [advancingRound, setAdvancingRound] = useState<boolean>(false);
    const [reopening, setReopening] = useState<boolean>(false);
    const [actionError, setActionError] = useState<string | null>(null);

    const currentCard = cardQueue[0] ?? null;

    // Refs for per-card telemetry and timers.
    const cardShownAtRef = useRef<number>(performance.now());
    const cardExpandedRef = useRef<boolean>(false);
    const cardViewedMobileRef = useRef<boolean>(false);
    const prefetchCacheRef = useRef<Map<string, HTMLImageElement>>(new Map());
    const blobUrlCacheRef = useRef<Map<string, string>>(new Map());
    const [resolvedUrls, setResolvedUrls] = useState<Record<string, string>>({});
    const syncChainRef = useRef<Promise<void>>(Promise.resolve());
    const pendingSyncIdsRef = useRef<Set<string>>(new Set());
    const swipedLocallyRef = useRef<Set<string>>(new Set());
    const stagedSwipeRef = useRef<StagedSwipe | null>(null);
    const stagedTimerRef = useRef<number | null>(null);
    const commentInputRef = useRef<HTMLInputElement | null>(null);

    stagedSwipeRef.current = stagedSwipe;

    // Reset per-card telemetry whenever the visible card changes.
    useEffect(() => {
        cardShownAtRef.current = performance.now();
        cardExpandedRef.current = false;
        cardViewedMobileRef.current = false;
        setExpandOpen(false);
    }, [currentCard?.design_id]);

    // Prefetch the next 3 cards' fold images in the background (with same-origin blob cache for instant <100ms swaps).
    useEffect(() => {
        if (typeof Image === 'undefined') {
            return;
        }
        const upcoming = cardQueue.slice(0, 4);
        const imgCache = prefetchCacheRef.current;
        const blobCache = blobUrlCacheRef.current;
        let cancelled = false;

        for (const item of upcoming) {
            const url = item.fold_url;
            if (!url) {
                continue;
            }

            if (!imgCache.has(url)) {
                const img = new Image();
                img.decoding = 'async';
                img.src = url;
                if (typeof img.decode === 'function') {
                    void img.decode().catch(() => undefined);
                }
                imgCache.set(url, img);

                if (imgCache.size > 12) {
                    const oldestKey = imgCache.keys().next().value;
                    if (oldestKey) {
                        imgCache.delete(oldestKey);
                    }
                }
            }

            if (url.startsWith('/') && !blobCache.has(url) && typeof URL.createObjectURL === 'function') {
                blobCache.set(url, url);
                void fetch(url, { credentials: 'same-origin' })
                    .then((res) => (res.ok ? res.blob() : null))
                    .then((blob) => {
                        if (!blob || cancelled) {
                            return;
                        }
                        const objectUrl = URL.createObjectURL(blob);
                        blobCache.set(url, objectUrl);
                        setResolvedUrls((prev) => ({ ...prev, [url]: objectUrl }));
                    })
                    .catch(() => undefined);
            }
        }

        return () => {
            cancelled = true;
        };
    }, [cardQueue]);

    useEffect(() => {
        const blobCache = blobUrlCacheRef.current;
        return () => {
            for (const value of blobCache.values()) {
                if (value.startsWith('blob:')) {
                    URL.revokeObjectURL(value);
                }
            }
            blobCache.clear();
        };
    }, []);

    // Focus comment input when toggled open.
    useEffect(() => {
        if (commentOpen) {
            window.setTimeout(() => {
                commentInputRef.current?.focus();
            }, 20);
        }
    }, [commentOpen]);

    const sessionId = session?.id ?? null;

    const applyNextState = useCallback((data: SwipeNextResponse) => {
        setSessionStatus(data.session_status);
        setRoundInfo(data.round);
        setConfidence(data.confidence);
        setCanFinish(data.can_finish);
        setCanUndo(data.can_undo);
        setEmptyLibrary(data.empty_library);
        setExhaustedLibrary(data.exhausted_library);
        setRoundSummary(data.round_summary);

        if (data.card) {
            const incoming = [data.card, ...(data.prefetch ?? [])].filter(
                (item) => !swipedLocallyRef.current.has(item.design_id),
            );
            setCardQueue(incoming);
        } else {
            setCardQueue([]);
        }
    }, []);

    const fetchRoundSummary = useCallback(async () => {
        if (!sessionId) {
            return;
        }
        setLoadingSummary(true);
        try {
            const summary = await fetchJson<SwipeSummary>(adminUrl(`taste/sessions/${sessionId}/summary`));
            setRoundSummary(summary);
        } catch {
            // Keep existing summary fallback if fetch fails temporarily.
        } finally {
            setLoadingSummary(false);
        }
    }, [sessionId]);

    const postSwipeWithRetries = useCallback(
        async (payload: RecordSwipePayload): Promise<RecordSwipeResponse | null> => {
            if (!sessionId) {
                return null;
            }
            const delays = [0, 600, 1500, 3000];
            let lastError = 'Failed to save swipe.';

            for (let attempt = 0; attempt < delays.length; attempt++) {
                const waitMs = delays[attempt] ?? 0;
                if (waitMs > 0) {
                    await sleep(waitMs);
                }

                // Bound each attempt so a hung request cannot stall the sync
                // chain (and with it the round-break Continue button) forever.
                const controller = new AbortController();
                const timeout = window.setTimeout(() => controller.abort(), 20_000);

                try {
                    const result = await fetchJson<RecordSwipeResponse>(
                        adminUrl(`taste/sessions/${sessionId}/swipes`),
                        {
                            method: 'POST',
                            headers: {
                                'Idempotency-Key': `${sessionId}:${payload.design_id}`,
                            },
                            body: JSON.stringify(payload),
                            signal: controller.signal,
                        },
                    );
                    return result;
                } catch (err) {
                    if (err instanceof ApiRequestError && err.status >= 400 && err.status < 500 && err.status !== 408 && err.status !== 429) {
                        lastError = err.message;
                        break;
                    }
                    lastError = err instanceof Error ? err.message : 'Network error';
                } finally {
                    window.clearTimeout(timeout);
                }
            }

            setFailedSwipes((prev) => {
                if (prev.some((entry) => entry.payload.design_id === payload.design_id)) {
                    return prev;
                }
                return [
                    ...prev,
                    {
                        id: `${sessionId}:${payload.design_id}`,
                        payload,
                        error: lastError,
                    },
                ];
            });

            return null;
        },
        [sessionId],
    );

    const enqueueSwipePost = useCallback(
        (payload: RecordSwipePayload) => {
            if (!sessionId) {
                return;
            }
            pendingSyncIdsRef.current.add(payload.design_id);
            setInFlightCount((c) => c + 1);

            syncChainRef.current = syncChainRef.current
                .catch(() => undefined)
                .then(async () => {
                    try {
                        const result = await postSwipeWithRetries(payload);
                        if (!result) {
                            return;
                        }

                        pendingSyncIdsRef.current.delete(payload.design_id);
                        setFailedSwipes((prev) =>
                            prev.filter((item) => item.payload.design_id !== payload.design_id),
                        );

                        const remainingPending =
                            pendingSyncIdsRef.current.size + (stagedSwipeRef.current ? 1 : 0);

                        setSessionStatus(result.session_status);
                        setConfidence(result.confidence);
                        // Eligibility always comes from the server (non-skip
                        // minimum); never upgrade it client-side from totals.
                        setCanFinish(result.can_finish);
                        setCanUndo(result.can_undo || remainingPending > 0);

                        const adjustedRemaining = Math.max(0, result.round.remaining_in_round - remainingPending);
                        const adjustedComplete =
                            result.round.round_size > 0 && adjustedRemaining === 0;

                        setRoundInfo({
                            ...result.round,
                            position: result.round.position + remainingPending,
                            remaining_in_round: adjustedRemaining,
                            round_complete: adjustedComplete,
                            total_swipes: result.round.total_swipes + remainingPending,
                        });

                        if (result.converged_now || result.reached_cap_now || result.session_status === 'concluded') {
                            setCardQueue([]);
                            return;
                        }

                        if (result.round_just_completed && remainingPending === 0) {
                            void fetchRoundSummary();
                            return;
                        }

                        // Refresh prefetch window when no local staged swipe is waiting.
                        // Never prefetch past a completed round: populating the card
                        // queue here would unmount the round-break view (and its
                        // Continue button) before the user taps Continue.
                        if (!stagedSwipeRef.current && remainingPending === 0 && !adjustedComplete) {
                            const prefetchController = new AbortController();
                            const prefetchTimeout = window.setTimeout(() => prefetchController.abort(), 20_000);

                            try {
                                const nextState = await fetchJson<SwipeNextResponse>(
                                    adminUrl(`taste/sessions/${sessionId}/next`),
                                    { signal: prefetchController.signal },
                                );
                                setCardQueue((prev) => {
                                    const filtered = (nextState.card ? [nextState.card, ...(nextState.prefetch ?? [])] : [])
                                        .filter((item) => !swipedLocallyRef.current.has(item.design_id));
                                    if (prev.length > 0 && filtered.length > 0) {
                                        const currentTop = prev[0];
                                        if (currentTop && filtered.some((c) => c.design_id === currentTop.design_id)) {
                                            const idx = filtered.findIndex((c) => c.design_id === currentTop.design_id);
                                            return filtered.slice(idx);
                                        }
                                        return prev;
                                    }
                                    return prev.length > 0 ? prev : filtered;
                                });
                            } catch {
                                // Non-fatal: next card is already prefetched locally.
                            } finally {
                                window.clearTimeout(prefetchTimeout);
                            }
                        }
                    } finally {
                        // Always clear this swipe from the pending set (also on
                        // failure, where the early return skips the delete above)
                        // and derive the counter from the set so it cannot drift
                        // and leave the round-break Continue button disabled.
                        pendingSyncIdsRef.current.delete(payload.design_id);
                        setInFlightCount(pendingSyncIdsRef.current.size);
                    }
                });
        },
        [fetchRoundSummary, postSwipeWithRetries, sessionId],
    );

    const clearStagedTimer = useCallback(() => {
        if (stagedTimerRef.current !== null) {
            window.clearTimeout(stagedTimerRef.current);
            stagedTimerRef.current = null;
        }
    }, []);

    const flushStagedSwipe = useCallback(() => {
        clearStagedTimer();
        const current = stagedSwipeRef.current;
        if (!current) {
            return;
        }
        stagedSwipeRef.current = null;
        setStagedSwipe(null);
        setWhyBannerOpen(false);
        setWhyBannerPaused(false);
        enqueueSwipePost(current.payload);
    }, [clearStagedTimer, enqueueSwipePost]);

    // Manage the 2-second auto-hide / flush timer for the post-verdict Why chips bar.
    useEffect(() => {
        clearStagedTimer();
        if (!stagedSwipe || !whyBannerOpen || whyBannerPaused) {
            return;
        }
        stagedTimerRef.current = window.setTimeout(() => {
            flushStagedSwipe();
        }, 2000);

        return () => clearStagedTimer();
    }, [stagedSwipe, whyBannerOpen, whyBannerPaused, clearStagedTimer, flushStagedSwipe]);

    // Flush any staged swipe on page unload/hide so no verdict is lost.
    useEffect(() => {
        const handlePageHide = () => {
            const current = stagedSwipeRef.current;
            if (!current || !sessionId) {
                return;
            }
            stagedSwipeRef.current = null;
            const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
            const token = match?.[1] ? decodeURIComponent(match[1]) : null;
            const headers: Record<string, string> = {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'Idempotency-Key': `${sessionId}:${current.payload.design_id}`,
            };
            if (token) {
                headers['X-XSRF-TOKEN'] = token;
            }
            void fetch(adminUrl(`taste/sessions/${sessionId}/swipes`), {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers,
                body: JSON.stringify(current.payload),
            }).catch(() => undefined);
        };

        window.addEventListener('pagehide', handlePageHide);
        return () => window.removeEventListener('pagehide', handlePageHide);
    }, [sessionId]);

    const handleVerdict = useCallback(
        (verdict: SwipeVerdict) => {
            if (!currentCard || sessionStatus !== 'running' || undoBusy || finishBusy) {
                return;
            }

            setActionError(null);

            // Flush any previously staged swipe immediately before advancing.
            if (stagedSwipeRef.current) {
                flushStagedSwipe();
            }

            const dwellMs = Math.max(0, Math.round(performance.now() - cardShownAtRef.current));
            const trimmedComment = draftComment.trim();

            const payload: RecordSwipePayload = {
                design_id: currentCard.design_id,
                verdict,
                chips: [...draftChips],
                comment: trimmedComment !== '' ? trimmedComment : null,
                dwell_ms: dwellMs,
                expanded: cardExpandedRef.current,
                viewed_mobile: cardViewedMobileRef.current,
            };

            const nextQueue = cardQueue.slice(1);
            swipedLocallyRef.current.add(currentCard.design_id);
            const optimisticTotal = roundInfo.total_swipes + 1;
            const optimisticRemaining = Math.max(0, roundInfo.remaining_in_round - 1);
            const optimisticRoundComplete = roundInfo.round_size > 0 && optimisticRemaining === 0;

            const previousRound = roundInfo;
            const previousConfidence = confidence;

            setCardQueue(nextQueue);
            setDraftChips([]);
            setDraftComment('');
            setCommentOpen(false);
            setChipsDrawerOpen(false);
            setCanUndo(true);

            setRoundInfo((prev) => ({
                ...prev,
                position: prev.position + 1,
                remaining_in_round: optimisticRemaining,
                round_complete: optimisticRoundComplete,
                total_swipes: optimisticTotal,
            }));

            if (optimisticRoundComplete) {
                // On the last card of a round, flush immediately so summary reflects all swipes.
                enqueueSwipePost(payload);
                return;
            }

            const staged: StagedSwipe = {
                card: currentCard,
                payload,
                previousRound,
                previousConfidence,
                previousCanFinish: canFinish,
            };
            stagedSwipeRef.current = staged;
            setStagedSwipe(staged);
            setWhyBannerOpen(true);
            setWhyBannerPaused(false);
        },
        [
            canFinish,
            cardQueue,
            confidence,
            currentCard,
            draftChips,
            draftComment,
            enqueueSwipePost,
            finishBusy,
            flushStagedSwipe,
            roundInfo,
            sessionStatus,
            undoBusy,
        ],
    );

    const toggleChip = useCallback(
        (chipKey: SwipeWhyChipKey) => {
            if (stagedSwipe && whyBannerOpen) {
                setWhyBannerPaused(true);
                setStagedSwipe((prev) => {
                    if (!prev) {
                        return null;
                    }
                    const exists = prev.payload.chips.includes(chipKey);
                    const nextChips = exists
                        ? prev.payload.chips.filter((c) => c !== chipKey)
                        : [...prev.payload.chips, chipKey];
                    const updated: StagedSwipe = {
                        ...prev,
                        payload: { ...prev.payload, chips: nextChips },
                    };
                    stagedSwipeRef.current = updated;
                    return updated;
                });
                return;
            }

            setDraftChips((prev) =>
                prev.includes(chipKey) ? prev.filter((c) => c !== chipKey) : [...prev, chipKey],
            );
        },
        [stagedSwipe, whyBannerOpen],
    );

    const handleUndo = useCallback(async () => {
        if (!sessionId || undoBusy || !canUndo || sessionStatus !== 'running') {
            return;
        }

        setActionError(null);

        // If the last swipe is still sitting in the local 2s Why-chip window, revert locally!
        if (stagedSwipeRef.current) {
            const staged = stagedSwipeRef.current;
            clearStagedTimer();
            stagedSwipeRef.current = null;
            swipedLocallyRef.current.delete(staged.card.design_id);
            setStagedSwipe(null);
            setWhyBannerOpen(false);
            setWhyBannerPaused(false);
            setCardQueue((prev) => [staged.card, ...prev]);
            setRoundInfo(staged.previousRound);
            setConfidence(staged.previousConfidence);
            setCanFinish(staged.previousCanFinish);
            setCanUndo(false);
            return;
        }

        setUndoBusy(true);
        try {
            await syncChainRef.current.catch(() => undefined);
            const undone = await fetchJson<UndoSwipeResponse>(
                adminUrl(`taste/sessions/${sessionId}/swipes/last`),
                { method: 'DELETE' },
            );
            if (undone.restored_design_id) {
                swipedLocallyRef.current.delete(undone.restored_design_id);
            }
            setRoundInfo(undone.round);
            setConfidence(undone.confidence);
            setCanFinish(undone.can_finish);
            setCanUndo(undone.can_undo);

            const refreshed = await fetchJson<SwipeNextResponse>(adminUrl(`taste/sessions/${sessionId}/next`));
            applyNextState(refreshed);
        } catch (err) {
            setActionError(err instanceof Error ? err.message : 'Unable to undo the last swipe.');
        } finally {
            setUndoBusy(false);
        }
    }, [applyNextState, canUndo, clearStagedTimer, sessionId, sessionStatus, undoBusy]);

    const handleRetryFailed = useCallback(async () => {
        if (failedSwipes.length === 0) {
            return;
        }
        const items = [...failedSwipes];
        for (const item of items) {
            enqueueSwipePost(item.payload);
        }
        await syncChainRef.current.catch(() => undefined);
    }, [enqueueSwipePost, failedSwipes]);

    const handleContinueRound = useCallback(async () => {
        if (!sessionId || advancingRound || inFlightCount > 0 || failedSwipes.length > 0) {
            return;
        }
        setActionError(null);
        setAdvancingRound(true);
        try {
            swipedLocallyRef.current.clear();
            const nextState = await fetchJson<SwipeNextResponse>(
                adminUrl(`taste/sessions/${sessionId}/next?advance=1`),
            );
            applyNextState(nextState);
        } catch (err) {
            setActionError(err instanceof Error ? err.message : 'Could not load next round.');
        } finally {
            setAdvancingRound(false);
        }
    }, [advancingRound, applyNextState, failedSwipes.length, inFlightCount, sessionId]);

    const handleFinish = useCallback(async () => {
        if (!sessionId || finishBusy || !canFinish || failedSwipes.length > 0) {
            return;
        }
        setActionError(null);
        setFinishBusy(true);
        try {
            if (stagedSwipeRef.current) {
                flushStagedSwipe();
            }
            await syncChainRef.current.catch(() => undefined);

            const finished = await fetchJson<FinishSessionResponse>(
                adminUrl(`taste/sessions/${sessionId}/finish`),
                { method: 'POST' },
            );
            setSessionStatus(finished.session_status);
            setConfidence(finished.confidence);
            setRoundInfo((prev) => ({ ...prev, total_swipes: finished.total_swipes }));
            setCardQueue([]);
        } catch (err) {
            setActionError(err instanceof Error ? err.message : 'Could not conclude session.');
        } finally {
            setFinishBusy(false);
        }
    }, [canFinish, failedSwipes.length, finishBusy, flushStagedSwipe, sessionId]);

    const handleKeepGoing = useCallback(async () => {
        if (!sessionId || reopening) {
            return;
        }
        setActionError(null);
        setReopening(true);
        try {
            swipedLocallyRef.current.clear();
            await fetchJson(adminUrl(`taste/projects/${project.id}/sessions/${sessionId}/reopen`), {
                method: 'POST',
            });
            const nextState = await fetchJson<SwipeNextResponse>(
                adminUrl(`taste/sessions/${sessionId}/next?advance=1`),
            );
            applyNextState(nextState);
        } catch (err) {
            setActionError(err instanceof Error ? err.message : 'Unable to reopen session.');
        } finally {
            setReopening(false);
        }
    }, [applyNextState, project.id, reopening, sessionId]);

    // Global keyboard shortcuts (SPEC §7.1).
    useEffect(() => {
        const handleKeyDown = (event: KeyboardEvent) => {
            const target = event.target as HTMLElement | null;
            const isTyping =
                target !== null &&
                (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable);

            if (isTyping) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    setCommentOpen(false);
                    target.blur();
                }
                return;
            }

            if (event.key === 'Escape') {
                if (expandOpen) {
                    setExpandOpen(false);
                    return;
                }
                if (commentOpen) {
                    setCommentOpen(false);
                    return;
                }
                if (chipsDrawerOpen) {
                    setChipsDrawerOpen(false);
                    return;
                }
            }

            if (event.key === ' ' || event.code === 'Space') {
                if (currentCard && sessionStatus === 'running' && !roundInfo.round_complete) {
                    event.preventDefault();
                    setExpandOpen((prev) => {
                        const next = !prev;
                        if (next) {
                            cardExpandedRef.current = true;
                        }
                        return next;
                    });
                }
                return;
            }

            if (expandOpen) {
                return;
            }

            if (event.key === 'z' || event.key === 'Z') {
                if (!event.metaKey && !event.ctrlKey && !event.altKey) {
                    event.preventDefault();
                    void handleUndo();
                } else if ((event.metaKey || event.ctrlKey) && !event.shiftKey) {
                    event.preventDefault();
                    void handleUndo();
                }
                return;
            }

            if (event.key === 'c' || event.key === 'C') {
                if (!event.metaKey && !event.ctrlKey && !event.altKey && currentCard && sessionStatus === 'running') {
                    event.preventDefault();
                    if (stagedSwipeRef.current && whyBannerOpen) {
                        setWhyBannerPaused(true);
                    }
                    setCommentOpen((prev) => !prev);
                }
                return;
            }

            if (!currentCard || sessionStatus !== 'running' || roundInfo.round_complete) {
                return;
            }

            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                handleVerdict('dislike');
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                handleVerdict('like');
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                handleVerdict('super_like');
            } else if (event.key === 'ArrowDown') {
                event.preventDefault();
                handleVerdict('skip');
            }
        };

        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [
        chipsDrawerOpen,
        commentOpen,
        currentCard,
        expandOpen,
        handleUndo,
        handleVerdict,
        roundInfo.round_complete,
        sessionStatus,
        whyBannerOpen,
    ]);

    const activeWhySelection = useMemo((): SwipeWhyChipKey[] => {
        if (stagedSwipe && whyBannerOpen) {
            return stagedSwipe.payload.chips;
        }
        return draftChips;
    }, [draftChips, stagedSwipe, whyBannerOpen]);

    const activeCommentValue = useMemo((): string => {
        if (stagedSwipe && whyBannerOpen) {
            return stagedSwipe.payload.comment ?? '';
        }
        return draftComment;
    }, [draftComment, stagedSwipe, whyBannerOpen]);

    const handleCommentChange = (value: string) => {
        if (stagedSwipe && whyBannerOpen) {
            setWhyBannerPaused(true);
            setStagedSwipe((prev) => {
                if (!prev) {
                    return null;
                }
                const trimmed = value.trim();
                const updated: StagedSwipe = {
                    ...prev,
                    payload: { ...prev.payload, comment: trimmed !== '' ? value : null },
                };
                stagedSwipeRef.current = updated;
                return updated;
            });
            return;
        }
        setDraftComment(value);
    };

    // Resolved groups instead of a precise countdown (draft-at-30 flow).
    const confidenceLabel = useMemo(() => {
        if (canFinish) {
            return 'Draft ready to review';
        }
        return `${confidence.settled_groups} of ${confidence.total_core_groups} groups resolved`;
    }, [canFinish, confidence]);

    const briefConstraint = useMemo(() => {
        const brief = project.brief ?? '';
        const line = brief
            .split('\n')
            .map((l) => l.replace(/^[\s#>*`-]+/, '').replace(/\*\*/g, '').trim())
            .find((l) => l.length > 12);
        if (!line) {
            return null;
        }
        return line.length > 160 ? `${line.slice(0, 157)}…` : line;
    }, [project.brief]);

    if (!session || !initialState) {
        return (
            <>
                <Head title={`${project.name} — Swipe`} />
                <div className="taste:flex taste:min-h-dvh taste:flex-col taste:items-center taste:justify-center taste:gap-4 taste:bg-background taste:p-4">
                    <DemoModeBadge />
                    <Card className="taste:w-full taste:max-w-md taste:shadow-card">
                        <CardHeader>
                            <CardTitle>No active evaluation session</CardTitle>
                            <CardDescription>
                                Start or restore an evaluation session for {project.name} before entering swipe mode.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <Button asChild>
                                <Link href={evaluationUrl}>Back to Evaluation</Link>
                            </Button>
                        </CardContent>
                    </Card>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title={`${project.name} — Swipe`} />

            <div
                className="taste:flex taste:h-dvh taste:w-full taste:flex-col taste:overflow-hidden taste:bg-background taste:text-foreground"
                data-testid="swipe-workspace"
            >
                {/* Top focus header: exit, confidence meter, undo, I'm done */}
                <header className="taste:flex taste:shrink-0 taste:flex-wrap taste:items-center taste:justify-between taste:gap-x-3 taste:gap-y-2 taste:border-b taste:border-border taste:bg-card/85 taste:px-3 taste:py-2.5 taste:backdrop-blur-xs taste:sm:flex-nowrap taste:sm:px-6">
                    <div className="taste:flex taste:min-w-0 taste:flex-1 taste:items-center taste:gap-2 taste:sm:flex-none">
                        <Button variant="ghost" size="sm" asChild className="taste:shrink-0 taste:px-2">
                            <Link href={evaluationUrl} aria-label="Exit swipe mode">
                                <X className="taste:size-4" />
                                <span className="taste:hidden taste:sm:inline">Exit</span>
                            </Link>
                        </Button>
                        <span className="taste:truncate taste:text-sm taste:font-medium taste:text-foreground">
                            {project.name}
                        </span>
                    </div>

                    {/* Confidence meter (SPEC §7.1: progress is confidence %, not a count) */}
                    <div
                        className="taste:order-3 taste:flex taste:w-full taste:basis-full taste:flex-col taste:gap-1 taste:sm:order-none taste:sm:w-auto taste:sm:max-w-xs taste:sm:flex-1 taste:sm:basis-auto"
                        data-testid="confidence-meter"
                    >
                        <div className="taste:flex taste:items-center taste:justify-between taste:gap-2 taste:text-[11px] taste:text-muted-foreground">
                            <span className="taste:truncate taste:font-medium taste:text-foreground">
                                Confidence
                            </span>
                            <span className="taste:shrink-0 taste:tabular-nums">{confidenceLabel}</span>
                        </div>
                        <div
                            className="taste:h-1.5 taste:w-full taste:overflow-hidden taste:rounded-full taste:bg-muted"
                            role="progressbar"
                            aria-valuenow={confidence.percent}
                            aria-valuemin={0}
                            aria-valuemax={100}
                            aria-label="Taste model confidence"
                        >
                            <div
                                className="taste:h-full taste:bg-primary taste:transition-all taste:duration-300"
                                style={{ width: `${confidence.percent}%` }}
                            />
                        </div>
                    </div>

                    <div className="taste:flex taste:shrink-0 taste:items-center taste:gap-1.5">
                        {failedSwipes.length > 0 && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => void handleRetryFailed()}
                                className="taste:border-destructive/50 taste:text-destructive"
                                title="Retry syncing failed swipes"
                                data-testid="retry-sync-button"
                            >
                                <RefreshCw className="taste:size-3.5" />
                                <span className="taste:hidden taste:sm:inline">
                                    Retry ({failedSwipes.length})
                                </span>
                            </Button>
                        )}

                        {sessionStatus === 'running' && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                disabled={!canUndo || undoBusy}
                                onClick={() => void handleUndo()}
                                title="Undo last swipe (Z)"
                                data-testid="undo-button"
                            >
                                <Undo2 className="taste:size-4" />
                                <span className="taste:hidden taste:sm:inline">Undo</span>
                            </Button>
                        )}

                        {sessionStatus === 'running' && canFinish && (
                            <Button
                                type="button"
                                size="sm"
                                disabled={finishBusy || failedSwipes.length > 0}
                                onClick={() => void handleFinish()}
                                data-testid="finish-button"
                            >
                                {finishBusy ? 'Finishing…' : 'Review draft'}
                            </Button>
                        )}
                    </div>
                </header>

                <div className="taste:flex taste:shrink-0 taste:justify-center taste:px-3 taste:pt-2.5">
                    <DemoModeBadge />
                </div>

                {actionError && (
                    <div
                        className="taste:flex taste:items-center taste:justify-between taste:gap-2 taste:border-b taste:border-destructive/30 taste:bg-destructive/10 taste:px-4 taste:py-2 taste:text-xs taste:text-destructive"
                        role="alert"
                    >
                        <div className="taste:flex taste:items-center taste:gap-2">
                            <AlertTriangle className="taste:size-3.5 taste:shrink-0" />
                            <span>{actionError}</span>
                        </div>
                        <button
                            type="button"
                            onClick={() => setActionError(null)}
                            className="taste:rounded taste:p-0.5 hover:taste:bg-destructive/15"
                            aria-label="Dismiss error"
                        >
                            <X className="taste:size-3.5" />
                        </button>
                    </div>
                )}

                {/* Main focus stage */}
                <main className="taste:relative taste:flex taste:min-h-0 taste:flex-1 taste:flex-col taste:items-center taste:justify-between taste:gap-3 taste:px-3 taste:py-3 taste:sm:px-6 taste:sm:py-4">
                    {sessionStatus === 'concluded' ? (
                        <ConvergedView
                            confidence={confidence}
                            round={roundInfo}
                            profileUrl={profileUrl}
                            reopening={reopening}
                            onKeepGoing={() => void handleKeepGoing()}
                        />
                    ) : roundInfo.round_complete && !currentCard ? (
                        <RoundBreakView
                            summary={roundSummary}
                            loadingSummary={loadingSummary}
                            confidence={confidence}
                            pendingSyncCount={inFlightCount}
                            failedSyncCount={failedSwipes.length}
                            syncError={failedSwipes[0]?.error ?? null}
                            advancing={advancingRound}
                            canFinish={canFinish}
                            canUndo={canUndo}
                            resumeLaterUrl={evaluationUrl}
                            onContinue={() => void handleContinueRound()}
                            onRetrySync={() => void handleRetryFailed()}
                            onUndo={() => void handleUndo()}
                            onFinish={() => void handleFinish()}
                        />
                    ) : emptyLibrary ? (
                        <div className="taste:flex taste:flex-1 taste:items-center taste:justify-center">
                            <Card className="taste:w-full taste:max-w-md taste:shadow-card">
                                <CardHeader>
                                    <CardTitle>No published designs yet</CardTitle>
                                    <CardDescription>
                                        Publish designs in the library before starting an evaluation swipe session.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="taste:flex taste:gap-2">
                                    <Button variant="outline" asChild>
                                        <Link href={evaluationUrl}>Back to Evaluation</Link>
                                    </Button>
                                    <Button asChild>
                                        <Link href={adminUrl('taste/library')}>Open library</Link>
                                    </Button>
                                </CardContent>
                            </Card>
                        </div>
                    ) : exhaustedLibrary || !currentCard ? (
                        <div className="taste:flex taste:flex-1 taste:items-center taste:justify-center">
                            <Card className="taste:w-full taste:max-w-md taste:shadow-card">
                                <CardHeader>
                                    <CardTitle>All available designs evaluated</CardTitle>
                                    <CardDescription>
                                        You have swiped every published design currently in the library ({roundInfo.total_swipes} total swipes).
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="taste:flex taste:flex-wrap taste:gap-2">
                                    {canFinish && (
                                        <Button type="button" onClick={() => void handleFinish()}>
                                            Review draft
                                        </Button>
                                    )}
                                    <Button variant="outline" asChild>
                                        <Link href={evaluationUrl}>Back to Evaluation</Link>
                                    </Button>
                                </CardContent>
                            </Card>
                        </div>
                    ) : (
                        <>
                            <div
                                className="taste:flex taste:w-full taste:max-w-3xl taste:shrink-0 taste:flex-col taste:items-center taste:gap-0.5 taste:px-2 taste:text-center"
                                data-testid="brief-prompt"
                            >
                                <p className="taste:text-sm taste:font-medium taste:text-foreground">
                                    Would this fit this brief?
                                </p>
                                {briefConstraint && (
                                    <p className="taste:line-clamp-2 taste:max-w-xl taste:text-xs taste:text-muted-foreground">
                                        {briefConstraint}
                                    </p>
                                )}
                            </div>

                            {/* Card viewport */}
                            <SwipeCardStage
                                card={currentCard}
                                resolvedFoldUrl={currentCard.fold_url ? (resolvedUrls[currentCard.fold_url] ?? currentCard.fold_url) : null}
                                disabled={undoBusy || finishBusy}
                                onVerdict={handleVerdict}
                                onExpand={() => {
                                    cardExpandedRef.current = true;
                                    setExpandOpen(true);
                                }}
                            />

                            {/* Bottom interaction dock: Why chips, optional comment, verdict buttons */}
                            <div className="taste:flex taste:w-full taste:max-w-3xl taste:shrink-0 taste:flex-col taste:gap-2">
                                {/* Post-verdict Why chips bar OR manual Why chips drawer */}
                                {((stagedSwipe && whyBannerOpen) || chipsDrawerOpen) && (
                                    <div
                                        onMouseEnter={() => {
                                            if (stagedSwipe && whyBannerOpen) {
                                                setWhyBannerPaused(true);
                                            }
                                        }}
                                        onMouseLeave={() => {
                                            if (stagedSwipe && whyBannerOpen && !commentOpen) {
                                                setWhyBannerPaused(false);
                                            }
                                        }}
                                        className="taste:flex taste:flex-col taste:gap-2 taste:rounded-lg taste:border taste:border-border taste:bg-card taste:p-2.5 taste:shadow-card"
                                        data-testid="why-chips-bar"
                                    >
                                        <div className="taste:flex taste:items-center taste:justify-between taste:gap-2">
                                            <span className="taste:text-xs taste:font-medium taste:text-foreground">
                                                {stagedSwipe && whyBannerOpen
                                                    ? `${VERDICT_PAST_TENSE[stagedSwipe.payload.verdict]} — why? (optional)`
                                                    : 'Why? Tag reasons before swiping (optional)'}
                                            </span>
                                            <div className="taste:flex taste:items-center taste:gap-1">
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        if (stagedSwipe && whyBannerOpen) {
                                                            setWhyBannerPaused(true);
                                                        }
                                                        setCommentOpen((prev) => !prev);
                                                    }}
                                                    className="taste:inline-flex taste:items-center taste:gap-1 taste:rounded taste:px-2 taste:py-0.5 taste:text-xs taste:text-muted-foreground hover:taste:bg-muted hover:taste:text-foreground"
                                                >
                                                    <MessageSquare className="taste:size-3" />
                                                    Comment
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        if (stagedSwipe && whyBannerOpen) {
                                                            flushStagedSwipe();
                                                        } else {
                                                            setChipsDrawerOpen(false);
                                                        }
                                                    }}
                                                    className="taste:inline-flex taste:items-center taste:gap-1 taste:rounded taste:px-2 taste:py-0.5 taste:text-xs taste:font-medium taste:text-primary hover:taste:bg-muted"
                                                    data-testid="why-done-button"
                                                >
                                                    <Check className="taste:size-3" />
                                                    Done
                                                </button>
                                            </div>
                                        </div>

                                        <div className="taste:flex taste:flex-wrap taste:gap-1.5">
                                            {whyChips.map((chip) => {
                                                const selected = activeWhySelection.includes(chip.key);
                                                return (
                                                    <button
                                                        key={chip.key}
                                                        type="button"
                                                        aria-pressed={selected}
                                                        onClick={() => toggleChip(chip.key)}
                                                        data-testid={`why-chip-${chip.key}`}
                                                        className={`taste:rounded-md taste:border taste:px-2.5 taste:py-1 taste:text-xs taste:transition-colors ${
                                                            selected
                                                                ? 'taste:border-primary taste:bg-primary taste:text-primary-foreground'
                                                                : chip.category === 'critique'
                                                                  ? 'taste:border-border taste:bg-muted/40 taste:italic taste:text-foreground hover:taste:bg-muted'
                                                                  : 'taste:border-border taste:bg-background taste:text-foreground hover:taste:bg-muted'
                                                        }`}
                                                    >
                                                        {chip.label}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </div>
                                )}

                                {/* Non-blocking comment bar */}
                                {commentOpen && (
                                    <div
                                        className="taste:flex taste:items-center taste:gap-2 taste:rounded-lg taste:border taste:border-border taste:bg-card taste:px-3 taste:py-2 taste:shadow-card"
                                        data-testid="comment-box"
                                    >
                                        <MessageSquare className="taste:size-4 taste:shrink-0 taste:text-muted-foreground" />
                                        <input
                                            ref={commentInputRef}
                                            type="text"
                                            value={activeCommentValue}
                                            onChange={(event) => handleCommentChange(event.target.value)}
                                            onKeyDown={(event) => {
                                                if (event.key === 'Enter') {
                                                    event.preventDefault();
                                                    setCommentOpen(false);
                                                }
                                            }}
                                            placeholder={
                                                stagedSwipe && whyBannerOpen
                                                    ? 'Add a note on the design you just swiped…'
                                                    : 'Add a note on this design (optional)…'
                                            }
                                            aria-label="Swipe comment"
                                            maxLength={2000}
                                            className="taste:min-w-0 taste:flex-1 taste:bg-transparent taste:text-sm taste:text-foreground taste:outline-none placeholder:taste:text-muted-foreground"
                                            data-testid="comment-input"
                                        />
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            onClick={() => setCommentOpen(false)}
                                        >
                                            Save
                                        </Button>
                                    </div>
                                )}

                                {/* Secondary utility row: Why chips toggle & Comment trigger (always reachable) */}
                                <div className="taste:flex taste:items-center taste:justify-between taste:gap-2 taste:px-0.5">
                                    <div className="taste:flex taste:items-center taste:gap-2">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                if (stagedSwipe && !whyBannerOpen) {
                                                    setWhyBannerOpen(true);
                                                    setWhyBannerPaused(true);
                                                } else {
                                                    setChipsDrawerOpen((prev) => !prev);
                                                }
                                            }}
                                            className={`taste:inline-flex taste:items-center taste:gap-1.5 taste:rounded-md taste:border taste:px-2.5 taste:py-1 taste:text-xs taste:transition-colors ${
                                                chipsDrawerOpen || draftChips.length > 0
                                                    ? 'taste:border-primary taste:bg-accent-tint taste:text-foreground'
                                                    : 'taste:border-border taste:bg-card taste:text-muted-foreground hover:taste:text-foreground'
                                            }`}
                                            data-testid="why-toggle-button"
                                        >
                                            <Tag className="taste:size-3.5" />
                                            <span>
                                                Why{draftChips.length > 0 ? ` (${draftChips.length})` : ''}
                                            </span>
                                        </button>

                                        <button
                                            type="button"
                                            onClick={() => {
                                                if (stagedSwipe && whyBannerOpen) {
                                                    setWhyBannerPaused(true);
                                                }
                                                setCommentOpen((prev) => !prev);
                                            }}
                                            className={`taste:inline-flex taste:items-center taste:gap-1.5 taste:rounded-md taste:border taste:px-2.5 taste:py-1 taste:text-xs taste:transition-colors ${
                                                commentOpen || draftComment.trim() !== ''
                                                    ? 'taste:border-primary taste:bg-accent-tint taste:text-foreground'
                                                    : 'taste:border-border taste:bg-card taste:text-muted-foreground hover:taste:text-foreground'
                                            }`}
                                            data-testid="comment-toggle-button"
                                        >
                                            <MessageSquare className="taste:size-3.5" />
                                            <span>
                                                {draftComment.trim() !== '' ? 'Note added' : 'Comment'}
                                            </span>
                                            <kbd className="taste:hidden taste:rounded taste:border taste:border-border taste:px-1 taste:font-mono taste:text-[10px] taste:sm:inline">
                                                C
                                            </kbd>
                                        </button>
                                    </div>

                                    <span className="taste:hidden taste:text-[11px] taste:text-muted-foreground taste:sm:inline">
                                        Swipe or use arrows · Space expand · Z undo
                                    </span>
                                </div>

                                {/* Large thumb-friendly verdict buttons */}
                                <div
                                    className="taste:grid taste:grid-cols-4 taste:gap-2"
                                    role="group"
                                    aria-label="Design verdict"
                                >
                                    <button
                                        type="button"
                                        disabled={undoBusy || finishBusy}
                                        onClick={() => handleVerdict('dislike')}
                                        data-testid="verdict-dislike"
                                        className="taste:flex taste:min-h-12 taste:items-center taste:justify-center taste:gap-1.5 taste:rounded-lg taste:border taste:border-border taste:bg-card taste:px-2 taste:py-2.5 taste:text-xs taste:font-medium taste:text-foreground taste:shadow-xs taste:transition-all hover:taste:border-rose-500/50 hover:taste:bg-rose-50/70 active:taste:scale-[0.98] dark:hover:taste:bg-rose-950/30 taste:sm:min-h-13 taste:sm:text-sm"
                                    >
                                        <ArrowLeft className="taste:size-4 taste:shrink-0 taste:text-rose-600 dark:taste:text-rose-400" />
                                        <span>Dislike</span>
                                    </button>

                                    <button
                                        type="button"
                                        disabled={undoBusy || finishBusy}
                                        onClick={() => handleVerdict('skip')}
                                        data-testid="verdict-skip"
                                        className="taste:flex taste:min-h-12 taste:items-center taste:justify-center taste:gap-1.5 taste:rounded-lg taste:border taste:border-border taste:bg-card taste:px-2 taste:py-2.5 taste:text-xs taste:font-medium taste:text-muted-foreground taste:shadow-xs taste:transition-all hover:taste:bg-muted/60 hover:taste:text-foreground active:taste:scale-[0.98] taste:sm:min-h-13 taste:sm:text-sm"
                                    >
                                        <ArrowDown className="taste:size-4 taste:shrink-0" />
                                        <span>Skip</span>
                                    </button>

                                    <button
                                        type="button"
                                        disabled={undoBusy || finishBusy}
                                        onClick={() => handleVerdict('like')}
                                        data-testid="verdict-like"
                                        className="taste:flex taste:min-h-12 taste:items-center taste:justify-center taste:gap-1.5 taste:rounded-lg taste:border taste:border-border taste:bg-card taste:px-2 taste:py-2.5 taste:text-xs taste:font-medium taste:text-foreground taste:shadow-xs taste:transition-all hover:taste:border-emerald-600/50 hover:taste:bg-emerald-50/70 active:taste:scale-[0.98] dark:hover:taste:bg-emerald-950/30 taste:sm:min-h-13 taste:sm:text-sm"
                                    >
                                        <ArrowRight className="taste:size-4 taste:shrink-0 taste:text-emerald-600 dark:taste:text-emerald-400" />
                                        <span>Like</span>
                                    </button>

                                    <button
                                        type="button"
                                        disabled={undoBusy || finishBusy}
                                        onClick={() => handleVerdict('super_like')}
                                        data-testid="verdict-super-like"
                                        className="taste:flex taste:min-h-12 taste:items-center taste:justify-center taste:gap-1.5 taste:rounded-lg taste:border taste:border-border taste:bg-card taste:px-2 taste:py-2.5 taste:text-xs taste:font-medium taste:text-foreground taste:shadow-xs taste:transition-all hover:taste:border-amber-600/50 hover:taste:bg-amber-50/70 active:taste:scale-[0.98] dark:hover:taste:bg-amber-950/30 taste:sm:min-h-13 taste:sm:text-sm"
                                    >
                                        <Sparkles className="taste:size-4 taste:shrink-0 taste:text-amber-600 dark:taste:text-amber-400" />
                                        <span className="taste:truncate">Super</span>
                                        <ArrowUp className="taste:hidden taste:size-3.5 taste:text-muted-foreground taste:sm:inline" />
                                    </button>
                                </div>
                            </div>
                        </>
                    )}
                </main>
            </div>

            <ExpandDesignFlyout
                card={currentCard}
                open={expandOpen}
                hideSourceByDefault={hideSource}
                onOpenChange={setExpandOpen}
                onViewMobile={() => {
                    cardViewedMobileRef.current = true;
                }}
            />
        </>
    );
}

SwipePage.bare = true;

export default SwipePage;
