import { Link } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { Button } from '@imajiner/admin-sdk/ui';
import { PlaceholderPage, ProjectTabs } from '@/components/PlaceholderPage.tsx';

export default function ProjectsEvaluation({ title, description, projectId }: { title: string; description: string; projectId: string }) {
    return (
        <PlaceholderPage
            title={title}
            description={description}
            breadcrumbs={[
                { label: 'Projects', href: adminUrl('taste/projects') },
                { label: projectId, href: adminUrl(`taste/projects/${projectId}`) },
                { label: title },
            ]}
            actions={
                <Button asChild>
                    <Link href={adminUrl(`taste/projects/${projectId}/swipe`)}>Open swipe mode</Link>
                </Button>
            }
        >
            <div className="taste:flex taste:flex-col taste:gap-4">
                <ProjectTabs projectId={projectId} active="evaluation" />
                <p>Evaluation session controls placeholder for {projectId}.</p>
            </div>
        </PlaceholderPage>
    );
}
