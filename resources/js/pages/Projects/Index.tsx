import { Link } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { Button } from '@imajiner/admin-sdk/ui';
import { PlaceholderPage } from '@/components/PlaceholderPage.tsx';

export default function ProjectsIndex({ title, description }: { title: string; description: string }) {
    return (
        <PlaceholderPage
            title={title}
            description={description}
            actions={
                <Button asChild>
                    <Link href={adminUrl('taste/projects/create')}>New project</Link>
                </Button>
            }
        />
    );
}
