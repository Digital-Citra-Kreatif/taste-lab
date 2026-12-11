import { adminUrl } from '@imajiner/admin-sdk';
import { PlaceholderPage, ProjectTabs } from '@/components/PlaceholderPage.tsx';

export default function ProjectsCreateRuns({ title, description, projectId }: { title: string; description: string; projectId: string }) {
    return (
        <PlaceholderPage
            title={title}
            description={description}
            breadcrumbs={[
                { label: 'Projects', href: adminUrl('taste/projects') },
                { label: projectId, href: adminUrl(`taste/projects/${projectId}`) },
                { label: title },
            ]}
        >
            <div className="taste:flex taste:flex-col taste:gap-4">
                <ProjectTabs projectId={projectId} active="create" />
                <p>Create runs, directions and exports placeholder for {projectId}.</p>
            </div>
        </PlaceholderPage>
    );
}
