import '../css/admin.css';
import { definePlugin, type PageLoader } from '@imajiner/admin-sdk';

const lazyPages: Record<string, PageLoader> = {
    'Taste/Projects/Index': () => import('@/pages/Projects/Index.tsx'),
    'Taste/Projects/Create': () => import('@/pages/Projects/Create.tsx'),
    'Taste/Projects/Edit': () => import('@/pages/Projects/Edit.tsx'),
    'Taste/Projects/Show': () => import('@/pages/Projects/Show.tsx'),
    'Taste/Projects/Evaluation': () => import('@/pages/Projects/Evaluation.tsx'),
    'Taste/Projects/Swipe': () => import('@/pages/Projects/Swipe.tsx'),
    'Taste/Projects/Profile': () => import('@/pages/Projects/Profile.tsx'),
    'Taste/Projects/CreateRuns': () => import('@/pages/Projects/CreateRuns.tsx'),
    'Taste/Library/Index': () => import('@/pages/Library/Index.tsx'),
    'Taste/Library/Show': () => import('@/pages/Library/Show.tsx'),
    'Taste/Library/Coverage': () => import('@/pages/Library/Coverage.tsx'),
    'Taste/Library/ReviewQueue': () => import('@/pages/Library/ReviewQueue.tsx'),
    'Taste/Library/Sources': () => import('@/pages/Library/Sources.tsx'),
    'Taste/Taxonomy/Index': () => import('@/pages/Taxonomy/Index.tsx'),
    'Taste/Ai/Usage': () => import('@/pages/Ai/Usage.tsx'),
    'Taste/Ai/Calls': () => import('@/pages/Ai/Calls.tsx'),
    'Taste/Settings/Edit': () => import('@/pages/Settings/Edit.tsx'),
};

definePlugin({ lazyPages });
