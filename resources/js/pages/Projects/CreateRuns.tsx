import { Head, router } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { Badge, Button, Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import { Download, FileJson, FileText, Heart, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { ProjectShell } from '@/components/ProjectShell.tsx';
import type { ProjectItem } from '@/types/projects.ts';

interface CloneEntry {
    design_id: string;
    site_name?: string | null;
    cosine?: number;
    is_near_copy?: number;
    layout_similarity?: number;
    source?: string;
}

interface CloneCheck {
    passed: boolean;
    status?: string;
    expected_comparisons?: number;
    completed_comparisons?: number;
    checks?: {
        reference_embeddings?: { expected: number; completed: number };
        library_nearest?: { expected: number; completed: number; index_size: number };
        decisions?: { expected: number; completed: number; attempted: number; uncalibrated: number };
    };
    review?: { decision: string; reviewer_id: number; reviewer_name?: string; reviewed_at: string; note: string };
    max_cosine?: number | null;
    failing_reference_id?: string | null;
    regenerated?: boolean;
    warnings?: string[];
    nearest_references?: CloneEntry[];
    nearest_library?: CloneEntry[];
}

interface ReferenceCard {
    id: string;
    site_name: string | null;
    url: string | null;
    thumb_url: string | null;
}

interface Direction {
    id: string;
    title: string;
    status: string;
    model: string | null;
    fold_url: string;
    full_url: string;
    mobile_url: string;
    html_url: string;
    leaning_traits: string[];
    leaning_trait_labels?: string[];
    clone_check: CloneCheck | null;
    clone_status?: string | null;
    export_blocked?: boolean;
    clone_review_url?: string;
    images: { id: string; url: string }[];
    export_zip_url: string;
}

interface Run {
    id: string;
    status: string;
    error: string | null;
    model: string | null;
    cost_usd: number | null;
    created_at: string | null;
    progress: { step: string; steps: string[]; updated_at?: string } | null;
    brief: Record<string, unknown> | null;
    reference_ids: string[];
    run_status_url?: string;
    status_url?: string;
    trait_map: {
        attribution?: string;
        traits?: Record<string, { reference_id: string; score: number; label?: string }>;
        citations?: Record<string, number>;
        uncovered_traits?: string[];
        disliked_traits?: string[];
        disliked_trait_labels?: string[];
    } | null;
    directions: Direction[];
    tokens_json_url: string;
    tokens_css_url: string;
    brief_md_url: string;
}

interface Props {
    project: ProjectItem;
    canManage: boolean;
    canRunCreate: boolean;
    createImagesEnabled?: boolean;
    hasConfirmedProfile: boolean;
    runs: Run[];
    references: Record<string, ReferenceCard>;
    status_url: string;
}

function cloneBadge(clone: CloneCheck | null, status: string) {
    if (status !== 'completed') return <Badge variant="outline">{status}</Badge>;
    if (!clone) return <Badge variant="outline">no clone check</Badge>;
    const cloneStatus = clone.status ?? (clone.passed ? 'passed' : 'flagged');
    if (cloneStatus === 'passed') {
        return <Badge>{clone.regenerated ? 'Passed after regeneration' : 'Clone check passed'}</Badge>;
    }
    if (cloneStatus === 'flagged') {
        return <Badge variant="destructive">Clone check flagged</Badge>;
    }
    if (cloneStatus === 'failed') {
        return <Badge variant="destructive">Clone check failed</Badge>;
    }
    if (cloneStatus === 'skipped') {
        return <Badge variant="outline">Clone check skipped — no embeddings</Badge>;
    }
    return <Badge variant="outline">Clone check incomplete</Badge>;
}

export default function ProjectsCreateRuns({ project, canManage, canRunCreate, createImagesEnabled = false, hasConfirmedProfile, runs, references, status_url }: Props) {
    const [busy, setBusy] = useState(false);
    const [generateImages, setGenerateImages] = useState(false);
    const [progressStep, setProgressStep] = useState<string | null>(null);
    const [reviewNotes, setReviewNotes] = useState<Record<string, string>>({});
    const wasProcessing = useRef(false);

    const latest = runs[0];
    const processing = latest?.status === 'processing' || latest?.status === 'pending';
    const runStatusUrl = processing
        ? (latest.run_status_url ?? `${status_url}?run_id=${latest.id}`)
        : null;

    useEffect(() => {
        if (!processing || runStatusUrl === null) {
            setProgressStep(null);
            return;
        }

        wasProcessing.current = true;
        const poll = async () => {
            try {
                const res = await fetch(runStatusUrl, { headers: { Accept: 'application/json' } });
                const data = (await res.json()) as { status?: string; progress?: { step?: string } | null };
                setProgressStep(data.progress?.step ?? null);
                if (data.status === 'completed' || data.status === 'failed') {
                    router.reload();
                }
            } catch {
                // transient poll failures are fine; next tick retries
            }
        };

        const id = window.setInterval(() => void poll(), 3000);
        return () => window.clearInterval(id);
    }, [processing, runStatusUrl]);

    const startRun = () => {
        setBusy(true);
        router.post(
            adminUrl(`taste/projects/${project.id}/create-runs`),
            { generate_images: generateImages },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    const vote = (generationId: string, verdict: 'like' | 'dislike') => {
        router.post(adminUrl(`taste/projects/${project.id}/generations/${generationId}/vote`), { verdict }, { preserveScroll: true });
    };

    const reviewClone = (direction: Direction, decision: 'approved' | 'rejected') => {
        const note = (reviewNotes[direction.id] ?? '').trim();
        if (!direction.clone_review_url || note.length < 3) return;
        router.post(direction.clone_review_url, { decision, note }, { preserveScroll: true });
    };

    return (
        <ProjectShell project={project} activeTab="create" canManage={canManage}>
            <Head title={`Create — ${project.name}`} />
            <div className="taste:flex taste:flex-col taste:gap-6">
                <div>
                    <h1 className="taste:text-2xl taste:font-semibold">Create</h1>
                    <p className="taste:text-muted-foreground taste:mt-1">
                        Synthesised directions from your confirmed profile and several liked references — never a copy of one.
                    </p>
                </div>

                {canRunCreate ? (
                    <Card>
                        <CardHeader>
                            <CardTitle>New create run</CardTitle>
                            <CardDescription>
                                {hasConfirmedProfile
                                    ? 'Uses the confirmed effective profile: reference set, trait map, brief + tokens, directions, clone check.'
                                    : 'Confirm a taste profile on the Profile tab first — Create needs it.'}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="taste:flex taste:flex-col taste:gap-3">
                            {createImagesEnabled ? (
                                <label className="taste:flex taste:items-center taste:gap-2 taste:text-sm">
                                    <input
                                        type="checkbox"
                                        checked={generateImages}
                                        onChange={(e) => setGenerateImages(e.target.checked)}
                                    />
                                    Generate hero/section images on the image tier (extra cost)
                                </label>
                            ) : null}
                            <div>
                                <Button onClick={startRun} disabled={busy || !hasConfirmedProfile || processing}>
                                    {processing ? 'Create run in progress…' : 'Run Create'}
                                </Button>
                                {processing ? (
                                    <span className="taste:ml-3 taste:text-sm taste:text-muted-foreground">
                                        Step: {progressStep ?? latest?.progress?.step ?? 'queued'} — this page refreshes automatically.
                                    </span>
                                ) : null}
                            </div>
                        </CardContent>
                    </Card>
                ) : null}

                {runs.length === 0 ? (
                    <p className="taste:text-muted-foreground">No create runs yet.</p>
                ) : (
                    runs.map((run) => (
                        <Card key={run.id}>
                            <CardHeader>
                                <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-3">
                                    <CardTitle className="taste:text-lg">Run {run.created_at ? new Date(run.created_at).toLocaleString() : run.id}</CardTitle>
                                    <Badge variant={run.status === 'failed' ? 'destructive' : 'outline'}>{run.status}</Badge>
                                    {run.model ? <span className="taste:text-xs taste:text-muted-foreground">{run.model}</span> : null}
                                    {run.cost_usd != null ? <span className="taste:text-xs taste:text-muted-foreground">${run.cost_usd.toFixed(4)}</span> : null}
                                </div>
                                <CardDescription>
                                    {run.reference_ids.length} references synthesized
                                    {run.trait_map?.traits ? ` · ${Object.keys(run.trait_map.traits).length} traits planned (intended influence)` : ''}
                                </CardDescription>
                                {run.error ? <p className="taste:text-sm taste:text-destructive">{run.error}</p> : null}
                                <div className="taste:flex taste:flex-wrap taste:gap-2">
                                    <Button asChild variant="outline" size="sm">
                                        <a href={run.tokens_json_url} target="_blank" rel="noreferrer">
                                            <FileJson className="taste:mr-1 taste:size-4" /> Tokens JSON
                                        </a>
                                    </Button>
                                    <Button asChild variant="outline" size="sm">
                                        <a href={run.tokens_css_url} target="_blank" rel="noreferrer">
                                            <FileText className="taste:mr-1 taste:size-4" /> Tokens CSS
                                        </a>
                                    </Button>
                                    <Button asChild variant="outline" size="sm">
                                        <a href={run.brief_md_url} target="_blank" rel="noreferrer">
                                            <FileText className="taste:mr-1 taste:size-4" /> Brief Markdown
                                        </a>
                                    </Button>
                                </div>
                            </CardHeader>
                            <CardContent className="taste:flex taste:flex-col taste:gap-8">
                                {run.trait_map?.traits ? (
                                    <div>
                                        <h3 className="taste:mb-1 taste:text-sm taste:font-semibold">Trait map — intended influence</h3>
                                        <p className="taste:mb-2 taste:text-xs taste:text-muted-foreground">
                                            Planned inspiration for the generator, not verified attribution of what the output used.
                                        </p>
                                        <div className="taste:flex taste:flex-wrap taste:gap-2">
                                            {Object.entries(run.trait_map.traits)
                                                .filter(([, entry]) => entry.label !== '')
                                                .map(([trait, entry]) => {
                                                const ref = references[entry.reference_id];
                                                return (
                                                    <span key={trait} className="taste:inline-flex taste:items-center taste:gap-1.5 taste:rounded-full taste:border taste:px-2.5 taste:py-1 taste:text-xs">
                                                        {ref?.thumb_url ? (
                                                            <img src={ref.thumb_url} alt="" className="taste:size-5 taste:rounded-sm taste:object-cover" />
                                                        ) : null}
                                                        <span>
                                                            {entry.label || trait} — intended influence from <strong>{ref?.site_name ?? 'a reference'}</strong>
                                                        </span>
                                                    </span>
                                                );
                                            })}
                                        </div>
                                        {run.trait_map.disliked_traits?.length ? (
                                            <p className="taste:mt-2 taste:text-xs taste:text-muted-foreground">
                                                Banned by dislikes: {(run.trait_map.disliked_trait_labels?.length ? run.trait_map.disliked_trait_labels : run.trait_map.disliked_traits).join(', ')}
                                            </p>
                                        ) : null}
                                    </div>
                                ) : null}

                                {run.directions.map((direction) => (
                                    <div key={direction.id} className="taste:flex taste:flex-col taste:gap-4 taste:border-t taste:pt-6 taste:scroll-mt-28">
                                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-3">
                                            <h3 className="taste:text-base taste:font-semibold">{direction.title}</h3>
                                            {cloneBadge(direction.clone_check, direction.status)}
                                            <span className="taste:text-xs taste:text-muted-foreground">
                                                Intended to lean on: {(direction.leaning_trait_labels?.length ? direction.leaning_trait_labels : direction.leaning_traits).join(', ') || '—'}
                                            </span>
                                        </div>

                                        {direction.status === 'completed' ? (
                                            <div className="taste:grid taste:gap-4 lg:taste:grid-cols-[2fr_1fr]">
                                                <div className="taste:flex taste:flex-col taste:gap-3">
                                                    <iframe
                                                        title={`${direction.title} preview`}
                                                        src={direction.html_url}
                                                        sandbox=""
                                                        referrerPolicy="no-referrer"
                                                        loading="lazy"
                                                        className="taste:h-[480px] taste:w-full taste:rounded-lg taste:border taste:bg-white"
                                                    />
                                                    <img
                                                        src={direction.fold_url}
                                                        alt={`${direction.title} fold screenshot`}
                                                        className="taste:w-full taste:rounded-lg taste:border taste:object-top"
                                                    />
                                                </div>
                                                <div className="taste:flex taste:flex-col taste:gap-3">
                                                    {direction.images.map((img) => (
                                                        <img
                                                            key={img.id}
                                                            src={img.url}
                                                            alt="Generated imagery"
                                                            className="taste:w-full taste:rounded-lg taste:border taste:object-cover"
                                                        />
                                                    ))}
                                                    {direction.clone_check ? (
                                                        <div className="taste:text-xs taste:text-muted-foreground">
                                                            <p>
                                                                Max reference cosine:{' '}
                                                                {direction.clone_check.max_cosine != null ? direction.clone_check.max_cosine.toFixed(3) : '—'} (fail ≥ 0.92)
                                                            </p>
                                                            {direction.clone_check.expected_comparisons != null ? (
                                                                <p>
                                                                    Comparisons completed: {direction.clone_check.completed_comparisons ?? 0}/
                                                                    {direction.clone_check.expected_comparisons}
                                                                    {direction.clone_check.checks?.decisions?.uncalibrated
                                                                        ? ` (${direction.clone_check.checks.decisions.uncalibrated} fallback/synthetic)`
                                                                        : ''}
                                                                </p>
                                                            ) : null}
                                                            {(direction.clone_check.nearest_references ?? []).map((entry) => (
                                                                <p key={entry.design_id}>
                                                                    {references[entry.design_id]?.site_name ?? entry.site_name ?? 'A reference'}: cosine{' '}
                                                                    {entry.cosine?.toFixed(3) ?? '—'}
                                                                    {entry.is_near_copy != null ? ` · near-copy ${entry.is_near_copy.toFixed(2)}` : ''}
                                                                    {entry.layout_similarity != null ? ` · layout ${entry.layout_similarity}/5` : ''}
                                                                    {entry.source && entry.source !== 'decisions' ? ` · ${entry.source} answer` : ''}
                                                                </p>
                                                            ))}
                                                            {(direction.clone_check.warnings ?? []).map((warning) => (
                                                                <p key={warning}>{warning}</p>
                                                            ))}
                                                            {direction.clone_check.review ? (
                                                                <p>
                                                                    Review: {direction.clone_check.review.decision} by{' '}
                                                                    {direction.clone_check.review.reviewer_name ?? direction.clone_check.review.reviewer_id} on{' '}
                                                                    {new Date(direction.clone_check.review.reviewed_at).toLocaleString()} — “
                                                                    {direction.clone_check.review.note}”
                                                                </p>
                                                            ) : null}
                                                        </div>
                                                    ) : null}
                                                    {direction.export_blocked ? (
                                                        <div className="taste:flex taste:flex-col taste:gap-2 taste:text-sm">
                                                            <p className="taste:text-muted-foreground">
                                                                ZIP export is blocked until a reviewer records a decision for this clone check.
                                                            </p>
                                                            <input
                                                                type="text"
                                                                value={reviewNotes[direction.id] ?? ''}
                                                                onChange={(e) =>
                                                                    setReviewNotes((prev) => ({ ...prev, [direction.id]: e.target.value }))
                                                                }
                                                                placeholder="Reviewer note (required)"
                                                                aria-label={`Reviewer note for ${direction.title}`}
                                                                className="taste:rounded-md taste:border taste:px-2 taste:py-1"
                                                            />
                                                            <div className="taste:flex taste:flex-wrap taste:gap-2">
                                                                <Button
                                                                    variant="outline"
                                                                    size="sm"
                                                                    onClick={() => reviewClone(direction, 'approved')}
                                                                    disabled={!canRunCreate || (reviewNotes[direction.id] ?? '').trim().length < 3}
                                                                >
                                                                    Approve export
                                                                </Button>
                                                                <Button
                                                                    variant="outline"
                                                                    size="sm"
                                                                    onClick={() => reviewClone(direction, 'rejected')}
                                                                    disabled={!canRunCreate || (reviewNotes[direction.id] ?? '').trim().length < 3}
                                                                >
                                                                    Reject export
                                                                </Button>
                                                            </div>
                                                        </div>
                                                    ) : null}
                                                    <div className="taste:flex taste:flex-wrap taste:gap-2">
                                                        <Button variant="outline" size="sm" onClick={() => vote(direction.id, 'like')} disabled={!canRunCreate}>
                                                            <Heart className="taste:mr-1 taste:size-4" /> Like
                                                        </Button>
                                                        <Button variant="outline" size="sm" onClick={() => vote(direction.id, 'dislike')} disabled={!canRunCreate}>
                                                            <X className="taste:mr-1 taste:size-4" /> Dislike
                                                        </Button>
                                                        {!direction.export_blocked ? (
                                                            <Button asChild variant="outline" size="sm">
                                                                <a href={direction.export_zip_url}>
                                                                    <Download className="taste:mr-1 taste:size-4" /> ZIP
                                                                </a>
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                    <p className="taste:text-xs taste:text-muted-foreground">
                                                        Like/dislike counts as a swipe in the generation round — the profile keeps learning.
                                                    </p>
                                                </div>
                                            </div>
                                        ) : (
                                            <p className="taste:text-sm taste:text-muted-foreground">Rendering / clone check in progress…</p>
                                        )}
                                    </div>
                                ))}
                            </CardContent>
                        </Card>
                    ))
                )}
            </div>
        </ProjectShell>
    );
}
