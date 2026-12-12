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
    aiProfile?: string;
    emberOnly?: boolean;
};

export default function TasteSettingsEdit({
    title,
    description,
    settingsNav,
    form: sections,
    values,
    emberOnly = false,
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
                {emberOnly ? (
                    <div className="taste:rounded-lg taste:border taste:border-amber-300 taste:bg-amber-50 taste:px-4 taste:py-3 taste:text-sm taste:text-amber-900 dark:taste:border-amber-800 dark:taste:bg-amber-950 dark:taste:text-amber-100">
                        <p className="taste:font-semibold">Ember-only mode is in effect (TASTE_AI_PROFILE=ember)</p>
                        <p className="taste:mt-1">
                            All tiers run on Meta muse-ember-1.1 with no OpenRouter fallbacks, Decisions requests go
                            straight to the Ember fallback (uncalibrated), and embeddings are deferred. The tier,
                            Decisions and embeddings values below are saved but ignored until TASTE_AI_PROFILE is
                            unset. Budgets and timeouts still apply.
                        </p>
                    </div>
                ) : null}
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
