import { adminUrl } from '@imajiner/admin-sdk';
import { PlaceholderPage, ProjectTabs } from '@/components/PlaceholderPage.tsx';

export default function ProjectsShow({ title, description, projectId }: { title: string; description: string; projectId: string }) {
    return (
        <PlaceholderPage
            title={title}
            description={description}
            breadcrumbs={[
                { label: 'Projects', href: adminUrl('taste/projects') },
                { label: projectId },
            ]}
        >
            <div className="taste:flex taste:flex-col taste:gap-4">
                <ProjectTabs projectId={projectId} active="overview" />
                <p>Project overview placeholder for {projectId}.</p>
            </div>
        </PlaceholderPage>
    );
}
