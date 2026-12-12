import { Head, useForm } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { PageHeader, useBreadcrumbs } from '@imajiner/admin-sdk/ui';
import { ProjectForm, type ProjectFormValues } from '@/components/ProjectForm.tsx';
import type { ProjectItem } from '@/types/projects.ts';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

export default function ProjectsEdit({
    project,
    industries,
}: {
    project: ProjectItem;
    industries: Record<string, string>;
}) {
    useBreadcrumbs([
        { label: 'Projects', href: adminUrl('taste/projects') },
        { label: project.name, href: adminUrl(`taste/projects/${project.id}`) },
        { label: 'Edit' },
    ]);

    const form = useForm<ProjectFormValues>({
        name: project.name,
        client_name: project.client_name ?? '',
        industry: project.industry ?? '',
        brief: project.brief ?? '',
    });

    const handleSubmit = () => {
        form.put(adminUrl(`taste/projects/${project.id}`));
    };

    return (
        <div className="taste:flex taste:flex-col taste:gap-6">
            <DemoModeBadge />
            <Head title={`Edit ${project.name}`} />

            <PageHeader
                title={`Edit ${project.name}`}
                description="Update project details and Markdown brief."
                back={{ href: adminUrl(`taste/projects/${project.id}`), label: project.name }}
            />

            <ProjectForm
                data={form.data}
                errors={form.errors}
                processing={form.processing}
                isDirty={form.isDirty}
                industries={industries}
                submitLabel="Save changes"
                cancelHref={adminUrl(`taste/projects/${project.id}`)}
                onChange={(field, value) => form.setData(field, value)}
                onSubmit={handleSubmit}
            />
        </div>
    );
}
