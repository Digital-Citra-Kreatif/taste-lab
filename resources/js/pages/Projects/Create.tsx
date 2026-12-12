import { Head, useForm } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { PageHeader, useBreadcrumbs } from '@imajiner/admin-sdk/ui';
import { ProjectForm, type ProjectFormValues } from '@/components/ProjectForm.tsx';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

export default function ProjectsCreate({ industries }: { industries: Record<string, string> }) {
    useBreadcrumbs([
        { label: 'Projects', href: adminUrl('taste/projects') },
        { label: 'New project' },
    ]);

    const form = useForm<ProjectFormValues>({
        name: '',
        client_name: '',
        industry: '',
        brief: '',
    });

    const handleSubmit = () => {
        form.post(adminUrl('taste/projects'));
    };

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <Head title="New project" />

            <PageHeader
                title="New project"
                description="Define the client, industry, and project brief before starting a taste evaluation."
                back={{ href: adminUrl('taste/projects'), label: 'Projects' }}
            />

            <ProjectForm
                data={form.data}
                errors={form.errors}
                processing={form.processing}
                isDirty={form.isDirty}
                industries={industries}
                submitLabel="Create project"
                cancelHref={adminUrl('taste/projects')}
                onChange={(field, value) => form.setData(field, value)}
                onSubmit={handleSubmit}
            />
        </div>
    );
}
