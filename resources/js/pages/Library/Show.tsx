import { adminUrl } from '@imajiner/admin-sdk';
import { PlaceholderPage } from '@/components/PlaceholderPage.tsx';

export default function LibraryShow({ title, description, designId }: { title: string; description: string; designId: string }) {
    return (
        <PlaceholderPage
            title={title}
            description={description}
            breadcrumbs={[
                { label: 'Library', href: adminUrl('taste/library') },
                { label: designId },
            ]}
        />
    );
}
