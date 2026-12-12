import { type FormEvent } from 'react';
import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { adminUrl } from '@imajiner/admin-sdk';
import {
    Button,
    FormSections,
    PageHeader,
    SettingsLayout,
    type SettingsNavEntry,
    type SettingsValue,
    useBreadcrumbs,
    useUnsavedChanges,
} from '@imajiner/admin-sdk/ui';
import { DemoModeBadge } from '@/components/DemoModeBadge.tsx';

type Props = {
    title: string;
    description: string;
    settingsNav: SettingsNavEntry[];
    form: unknown[];
    values: Record<string, SettingsValue>;
};

export default function TasteSettingsEdit({
    title,
    description,
    settingsNav,
    form: sections,
    values,
}: Props) {
    useBreadcrumbs([{ label: 'Settings', href: adminUrl('settings') }, { label: 'Taste Lab' }]);

    const form = useForm<Record<string, SettingsValue>>(values);

    const save = () => {
        if (form.processing) return;
        form.put(adminUrl('settings/taste'), {
            preserveScroll: true,
            onSuccess: (page) => {
                const nextValues = (page.props as { values?: Record<string, SettingsValue> }).values;
                if (nextValues) {
                    form.setDefaults(nextValues);
                    form.setData(nextValues);
                }
            },
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        save();
    };

    useUnsavedChanges(form.isDirty, save);

    return (
        <SettingsLayout items={settingsNav} current="taste">
            <DemoModeBadge />
            <Head title={title} />
            <form onSubmit={submit} className="taste:flex taste:max-w-5xl taste:flex-col taste:gap-6">
                <PageHeader
                    title={title}
                    description={description}
                    actions={
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <LoaderCircle className="taste:animate-spin" />}
                            Save
                        </Button>
                    }
                />
                <FormSections
                    sections={sections}
                    data={form.data}
                    errors={form.errors}
                    storageKey="sunrice:settings:taste"
                    onChange={(name, value) => form.setData(name, value)}
                />
            </form>
        </SettingsLayout>
    );
}
