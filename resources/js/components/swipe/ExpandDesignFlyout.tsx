import {
    Button,
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@imajiner/admin-sdk/ui';
import { ExternalLink, Eye, EyeOff, Monitor, Smartphone } from 'lucide-react';
import { useEffect, useState } from 'react';
import { blurhashToDataUrl } from '@/lib/blurhash.ts';
import type { SwipeCard } from '@/types/swipe.ts';

interface ExpandDesignFlyoutProps {
    card: SwipeCard | null;
    open: boolean;
    hideSourceByDefault: boolean;
    onOpenChange: (open: boolean) => void;
    onViewMobile: () => void;
}

export function ExpandDesignFlyout({
    card,
    open,
    hideSourceByDefault,
    onOpenChange,
    onViewMobile,
}: ExpandDesignFlyoutProps) {
    const [viewport, setViewport] = useState<'desktop' | 'mobile'>('desktop');
    const [showSource, setShowSource] = useState(!hideSourceByDefault);
    const [loadedUrl, setLoadedUrl] = useState<string | null>(null);

    useEffect(() => {
        if (open) {
            setViewport('desktop');
            setShowSource(!hideSourceByDefault);
            setLoadedUrl(null);
        }
    }, [open, card?.design_id, hideSourceByDefault]);

    if (!card) {
        return null;
    }

    const desktopImage = card.full_url ?? card.fold_url;
    const mobileImage = card.mobile_url;
    const activeImage = viewport === 'mobile' ? mobileImage : desktopImage;
    const blurDataUrl = blurhashToDataUrl(card.blurhash);
    const isLoaded = activeImage !== null && loadedUrl === activeImage;

    const handleSwitchViewport = (next: 'desktop' | 'mobile') => {
        setViewport(next);
        if (next === 'mobile') {
            onViewMobile();
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="taste:flex taste:h-[92dvh] taste:w-[calc(100%-1.5rem)] taste:max-w-5xl taste:flex-col taste:gap-0 taste:overflow-hidden taste:p-0 taste:sm:w-[calc(100%-3rem)]"
                data-testid="expand-flyout"
            >
                <div className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-2 taste:border-b taste:border-border taste:bg-card taste:px-4 taste:py-3 taste:pr-12">
                    <div className="taste:flex taste:flex-col taste:gap-0.5">
                        <DialogTitle className="taste:text-sm taste:font-semibold taste:text-foreground">
                            Full-page preview
                        </DialogTitle>
                        <DialogDescription className="taste:text-xs taste:text-muted-foreground">
                            Scroll to inspect the full capture. Press Space or Esc to close.
                        </DialogDescription>
                    </div>

                    <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                        <div
                            className="taste:inline-flex taste:rounded-lg taste:border taste:border-border taste:bg-muted/40 taste:p-0.5"
                            role="group"
                            aria-label="Capture viewport"
                        >
                            <button
                                type="button"
                                onClick={() => handleSwitchViewport('desktop')}
                                className={`taste:inline-flex taste:items-center taste:gap-1.5 taste:rounded-md taste:px-2.5 taste:py-1 taste:text-xs taste:font-medium taste:transition-colors ${
                                    viewport === 'desktop'
                                        ? 'taste:bg-background taste:text-foreground taste:shadow-xs'
                                        : 'taste:text-muted-foreground hover:taste:text-foreground'
                                }`}
                                data-testid="toggle-desktop"
                            >
                                <Monitor className="taste:size-3.5" />
                                Desktop
                            </button>
                            <button
                                type="button"
                                disabled={!mobileImage}
                                onClick={() => handleSwitchViewport('mobile')}
                                className={`taste:inline-flex taste:items-center taste:gap-1.5 taste:rounded-md taste:px-2.5 taste:py-1 taste:text-xs taste:font-medium taste:transition-colors disabled:taste:cursor-not-allowed disabled:taste:opacity-45 ${
                                    viewport === 'mobile'
                                        ? 'taste:bg-background taste:text-foreground taste:shadow-xs'
                                        : 'taste:text-muted-foreground hover:taste:text-foreground'
                                }`}
                                data-testid="toggle-mobile"
                            >
                                <Smartphone className="taste:size-3.5" />
                                Mobile
                            </button>
                        </div>

                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setShowSource((prev) => !prev)}
                            data-testid="toggle-source"
                        >
                            {showSource ? (
                                <>
                                    <EyeOff className="taste:size-3.5" />
                                    Hide source
                                </>
                            ) : (
                                <>
                                    <Eye className="taste:size-3.5" />
                                    Show source
                                </>
                            )}
                        </Button>
                    </div>
                </div>

                {showSource && (
                    <div
                        className="taste:flex taste:flex-wrap taste:items-center taste:justify-between taste:gap-2 taste:border-b taste:border-border taste:bg-muted/30 taste:px-4 taste:py-2.5 taste:text-xs"
                        data-testid="source-panel"
                    >
                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-x-3 taste:gap-y-1">
                            <span className="taste:font-medium taste:text-foreground">
                                {card.source.site_name ?? 'Untitled site'}
                            </span>
                            {card.source.source_name && (
                                <span className="taste:text-muted-foreground">
                                    Source: {card.source.source_name}
                                </span>
                            )}
                            {card.source.industry && (
                                <span className="taste:text-muted-foreground">
                                    Industry: {card.source.industry.replace(/_/g, ' ')}
                                </span>
                            )}
                        </div>

                        <a
                            href={card.source.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="taste:inline-flex taste:items-center taste:gap-1 taste:font-mono taste:text-xs taste:text-primary hover:taste:underline"
                        >
                            {card.source.url}
                            <ExternalLink className="taste:size-3" />
                        </a>
                    </div>
                )}

                <div className="taste:flex-1 taste:overflow-y-auto taste:bg-muted/40 taste:p-4 taste:sm:p-6">
                    {activeImage ? (
                        <div
                            className={`taste:relative taste:mx-auto taste:overflow-hidden taste:rounded-lg taste:border taste:border-border taste:bg-card taste:shadow-card ${
                                viewport === 'mobile' ? 'taste:max-w-[390px]' : 'taste:max-w-4xl'
                            }`}
                        >
                            {blurDataUrl && !isLoaded && (
                                <img
                                    src={blurDataUrl}
                                    alt=""
                                    aria-hidden="true"
                                    className="taste:aspect-[16/10] taste:w-full taste:object-cover taste:blur-sm"
                                />
                            )}
                            <img
                                src={activeImage}
                                alt={
                                    showSource && card.source.site_name
                                        ? `${card.source.site_name} (${viewport} capture)`
                                        : `Design preview (${viewport} capture)`
                                }
                                onLoad={() => setLoadedUrl(activeImage)}
                                className={`taste:block taste:h-auto taste:w-full taste:transition-opacity taste:duration-200 ${
                                    isLoaded || !blurDataUrl ? 'taste:opacity-100' : 'taste:opacity-0'
                                }`}
                            />
                            {viewport === 'desktop' && card.full_truncated && (
                                <p className="taste:border-t taste:border-border taste:bg-muted/30 taste:px-3 taste:py-2 taste:text-center taste:text-xs taste:text-muted-foreground">
                                    Page height exceeded 12,000 px and was cropped at capture time.
                                </p>
                            )}
                        </div>
                    ) : (
                        <div className="taste:mx-auto taste:flex taste:max-w-lg taste:flex-col taste:items-center taste:justify-center taste:gap-2 taste:rounded-lg taste:border taste:border-dashed taste:border-border taste:bg-card taste:p-8 taste:text-center">
                            <p className="taste:text-sm taste:font-medium taste:text-foreground">
                                {viewport === 'mobile' ? 'Mobile capture unavailable' : 'Full-page capture unavailable'}
                            </p>
                            <p className="taste:text-xs taste:text-muted-foreground">
                                {card.headline_summary ?? 'No screenshot file is attached to this capture yet.'}
                            </p>
                        </div>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
