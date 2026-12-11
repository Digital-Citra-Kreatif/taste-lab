import { Card, CardContent, PageHeader, SettingsLayout, useBreadcrumbs, type SettingsNavEntry } from '@imajiner/admin-sdk/ui';

export default function TasteSettingsEdit({
    title,
    description,
    settingsNav,
}: {
    title: string;
    description: string;
    settingsNav: SettingsNavEntry[];
}) {
    useBreadcrumbs([{ label: 'Settings' }, { label: 'Taste Lab' }]);

    return (
        <SettingsLayout items={settingsNav} current="taste">
            <div className="taste:flex taste:flex-col taste:gap-6">
                <PageHeader title={title} description={description} />
                <Card>
                    <CardContent className="taste:py-6 taste:text-sm taste:text-muted-foreground">
                        Placeholder page for model tiers, budgets, evaluation defaults and quality thresholds.
                    </CardContent>
                </Card>
            </div>
        </SettingsLayout>
    );
}
