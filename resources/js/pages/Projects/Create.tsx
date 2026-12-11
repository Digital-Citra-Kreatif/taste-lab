import { adminUrl } from '@imajiner/admin-sdk';
import { PlaceholderPage } from '@/components/PlaceholderPage.tsx';

export default function ProjectsCreate({ title, description }: { title: string; description: string }) {
    return (
        <PlaceholderPage
            title={title}
            description={description}
            breadcrumbs={[
                { label: 'Projects', href: adminUrl('taste/projects') },
                { label: title },
            ]}
        />
    );
}
