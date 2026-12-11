import { Head } from '@inertiajs/react';
import { EvaluationPanel } from '@/components/EvaluationPanel.tsx';
import { ProjectShell } from '@/components/ProjectShell.tsx';
import type { ProjectShowProps } from '@/types/projects.ts';

export default function ProjectsEvaluation({
    project,
    sessions,
    earlierProjects,
    canManage,
}: ProjectShowProps) {
    return (
        <>
            <Head title={`${project.name} — Evaluation`} />

            <ProjectShell project={project} activeTab="evaluation" canManage={canManage}>
                <EvaluationPanel
                    project={project}
                    sessions={sessions}
                    earlierProjects={earlierProjects}
                    canManage={canManage}
                />
            </ProjectShell>
        </>
    );
}
