import { adminUrl } from '@imajiner/admin-sdk';
import { PlaceholderPage } from '@/components/PlaceholderPage.tsx';

export default function LibraryReviewQueue({ title, description }: { title: string; description: string }) {
    return (
        <PlaceholderPage
            title={title}
            description={description}
            breadcrumbs={[
                { label: 'Library', href: adminUrl('taste/library') },
                { label: title },
            ]}
        />
    );
}
