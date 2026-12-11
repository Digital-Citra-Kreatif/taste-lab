import { Head, router } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { Badge, Button, Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import { Download, FileJson, FileText, Heart, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { ProjectShell } from '@/components/ProjectShell.tsx';
import type { ProjectItem } from '@/types/projects.ts';

interface CloneEntry {
    design_id: string;
    cosine?: number;
    is_near_copy?: number;
    layout_similarity?: number;
}

interface CloneCheck {
    passed: boolean;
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
    clone_check: CloneCheck | null;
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
    trait_map: {
        traits?: Record<string, { reference_id: string; score: number }>;
        citations?: Record<string, number>;
        uncovered_traits?: string[];
        disliked_traits?: string[];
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
    hasConfirmedProfile: boolean;
    runs: Run[];
    references: Record<string, ReferenceCard>;
    status_url: string;
}

function cloneBadge(clone: CloneCheck | null, status: string) {
    if (status !== 'completed') return <Badge variant="outline">{status}</Badge>;
    if (!clone) return <Badge variant="outline">no clone check</Badge>;
    if (clone.passed) {
        return <Badge>{clone.regenerated ? 'Passed after regeneration' : 'Clone check passed'}</Badge>;
    }
    return <Badge variant="destructive">Clone warning</Badge>;
}

export default function ProjectsCreateRuns({ project, canManage, canRunCreate, hasConfirmedProfile, runs, references, status_url }: Props) {
    const [busy, setBusy] = useState(false);
    const [generateImages, setGenerateImages] = useState(false);
    const [progressStep, setProgressStep] = useState<string | null>(null);
    const wasProcessing = useRef(false);

    const latest = runs[0];
    const processing = latest?.status === 'processing' || latest?.status === 'pending';

    useEffect(() => {
        if (!processing) {
            setProgressStep(null);
            return;
        }

        wasProcessing.current = true;
        const poll = async () => {
            try {
                const res = await fetch(status_url, { headers: { Accept: 'application/json' } });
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
    }, [processing, status_url]);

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
                            <label className="taste:flex taste:items-center taste:gap-2 taste:text-sm">
                                <input
                                    type="checkbox"
                                    checked={generateImages}
                                    onChange={(e) => setGenerateImages(e.target.checked)}
                                />
                                Generate hero/section images on the image tier (extra cost)
                            </label>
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
                                    {run.trait_map?.traits ? ` · ${Object.keys(run.trait_map.traits).length} traits mapped` : ''}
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
                                        <h3 className="taste:mb-2 taste:text-sm taste:font-semibold">Trait map — every trait cites its source reference</h3>
                                        <div className="taste:flex taste:flex-wrap taste:gap-2">
                                            {Object.entries(run.trait_map.traits).map(([trait, entry]) => {
                                                const ref = references[entry.reference_id];
                                                return (
                                                    <span key={trait} className="taste:inline-flex taste:items-center taste:gap-1.5 taste:rounded-full taste:border taste:px-2.5 taste:py-1 taste:text-xs">
                                                        {ref?.thumb_url ? (
                                                            <img src={ref.thumb_url} alt="" className="taste:size-5 taste:rounded-sm taste:object-cover" />
                                                        ) : null}
                                                        <span>
                                                            {trait} from <strong>{ref?.site_name ?? entry.reference_id}</strong>
                                                        </span>
                                                    </span>
                                                );
                                            })}
                                        </div>
                                        {run.trait_map.disliked_traits?.length ? (
                                            <p className="taste:mt-2 taste:text-xs taste:text-muted-foreground">
                                                Banned by dislikes: {run.trait_map.disliked_traits.join(', ')}
                                            </p>
                                        ) : null}
                                    </div>
                                ) : null}

                                {run.directions.map((direction) => (
                                    <div key={direction.id} className="taste:flex taste:flex-col taste:gap-4 taste:border-t taste:pt-6">
                                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-3">
                                            <h3 className="taste:text-base taste:font-semibold">{direction.title}</h3>
                                            {cloneBadge(direction.clone_check, direction.status)}
                                            <span className="taste:text-xs taste:text-muted-foreground">
                                                Leans on: {direction.leaning_traits.join(', ') || '—'}
                                            </span>
                                        </div>

                                        {direction.status === 'completed' ? (
                                            <div className="taste:grid taste:gap-4 lg:taste:grid-cols-[2fr_1fr]">
                                                <a href={direction.html_url} target="_blank" rel="noreferrer">
                                                    <img
                                                        src={direction.fold_url}
                                                        alt={`${direction.title} fold screenshot`}
                                                        className="taste:w-full taste:rounded-lg taste:border taste:object-top"
                                                    />
                                                </a>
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
                                                            {(direction.clone_check.nearest_references ?? []).map((entry) => (
                                                                <p key={entry.design_id}>
                                                                    {references[entry.design_id]?.site_name ?? entry.design_id}: cosine{' '}
                                                                    {entry.cosine?.toFixed(3) ?? '—'}
                                                                    {entry.is_near_copy != null ? ` · near-copy ${entry.is_near_copy.toFixed(2)}` : ''}
                                                                    {entry.layout_similarity != null ? ` · layout ${entry.layout_similarity}/5` : ''}
                                                                </p>
                                                            ))}
                                                            {(direction.clone_check.warnings ?? []).map((warning) => (
                                                                <p key={warning} className="taste:text-destructive">{warning}</p>
                                                            ))}
                                                        </div>
                                                    ) : null}
                                                    <div className="taste:flex taste:flex-wrap taste:gap-2">
                                                        <Button variant="outline" size="sm" onClick={() => vote(direction.id, 'like')} disabled={!canRunCreate}>
                                                            <Heart className="taste:mr-1 taste:size-4" /> Like
                                                        </Button>
                                                        <Button variant="outline" size="sm" onClick={() => vote(direction.id, 'dislike')} disabled={!canRunCreate}>
                                                            <X className="taste:mr-1 taste:size-4" /> Dislike
                                                        </Button>
                                                        <Button asChild variant="outline" size="sm">
                                                            <a href={direction.export_zip_url}>
                                                                <Download className="taste:mr-1 taste:size-4" /> ZIP
                                                            </a>
                                                        </Button>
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
