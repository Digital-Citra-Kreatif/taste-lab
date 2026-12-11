import { Badge } from '@imajiner/admin-sdk/ui';

export function DesignStatusBadge({ status }: { status: string }) {
    const variant =
        status === 'published'
            ? 'success'
            : status === 'review'
              ? 'warning'
              : status === 'rejected'
                ? 'destructive'
                : status === 'duplicate'
                  ? 'outline'
                  : 'secondary';

    return <Badge variant={variant}>{status}</Badge>;
}

export function AttributeSourceBadge({ source }: { source: 'manual' | 'ai' | 'measured' | 'none' }) {
    if (source === 'manual') {
        return <Badge variant="default">manual</Badge>;
    }
    if (source === 'measured') {
        return <Badge variant="secondary">measured</Badge>;
    }
    if (source === 'ai') {
        return <Badge variant="outline">AI</Badge>;
    }
    return <Badge variant="ghost">untagged</Badge>;
}

export function CrawlStatusBadge({ status }: { status: string }) {
    const variant =
        status === 'completed'
            ? 'success'
            : status === 'running' || status === 'pending'
              ? 'warning'
              : status === 'failed'
                ? 'destructive'
                : 'secondary';

    return <Badge variant={variant}>{status}</Badge>;
}
