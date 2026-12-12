import { usePage } from '@inertiajs/react';
import { Badge } from '@imajiner/admin-sdk/ui';

/**
 * In-flow "demo mode" badge shown across the Taste Lab admin whenever
 * TASTE_FAKE_AI is on (shared Inertia prop `tasteFakeAi` from the panel).
 * Fake AI must never be mistaken for real model output. The badge is
 * rendered in normal document flow (its own centred row) so it can never
 * overlap page headings, prompts, or sticky bars at any viewport.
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
            className="taste:flex taste:shrink-0 taste:justify-center"
        >
            <Badge variant="warning">Demo mode — fake AI (TASTE_FAKE_AI)</Badge>
        </div>
    );
}
