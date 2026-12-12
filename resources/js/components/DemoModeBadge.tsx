import { usePage } from '@inertiajs/react';
import { Badge } from '@imajiner/admin-sdk/ui';

/**
 * Fixed "demo mode" badge shown across the Taste Lab admin whenever
 * TASTE_FAKE_AI is on (shared Inertia prop `tasteFakeAi` from the panel).
 * Fake AI must never be mistaken for real model output.
 */
export function DemoModeBadge() {
    const page = usePage<{ tasteFakeAi?: boolean }>();
    const fakeAi = (page.props as { tasteFakeAi?: boolean }).tasteFakeAi ?? false;

    if (!fakeAi) {
        return null;
    }

    return (
        <div
            data-testid="demo-mode-badge"
            className="taste:pointer-events-none taste:fixed taste:bottom-4 taste:left-4 taste:z-50"
        >
            <Badge variant="warning">Demo mode — fake AI (TASTE_FAKE_AI)</Badge>
        </div>
    );
}
