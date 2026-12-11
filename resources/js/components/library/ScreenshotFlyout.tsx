import { useEffect } from 'react';
import { X } from 'lucide-react';
import { Badge } from '@imajiner/admin-sdk/ui';

interface ScreenshotFlyoutProps {
    open: boolean;
    onClose: () => void;
    title: string;
    subtitle?: string;
    imageUrl: string | null;
    truncated?: boolean;
    variantLabel?: string;
}

/**
 * Scrollable full-page screenshot flyout with a darkened backdrop and plain X close button.
 */
export function ScreenshotFlyout({
    open,
    onClose,
    title,
    subtitle,
    imageUrl,
    truncated = false,
    variantLabel = 'Full page (1440w)',
}: ScreenshotFlyoutProps) {
    useEffect(() => {
        if (!open) {
            return;
        }
        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                onClose();
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [open, onClose]);

    if (!open) {
        return null;
    }

    return (
        <div
            className="taste:fixed taste:inset-0 taste:z-50 taste:flex taste:justify-end taste:bg-black/55 taste:backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
            aria-label={title}
            onClick={(e) => {
                if (e.target === e.currentTarget) {
                    onClose();
                }
            }}
        >
            <div className="taste:flex taste:h-full taste:w-full taste:max-w-4xl taste:flex-col taste:border-l taste:border-border taste:bg-background taste:shadow-pop">
                <div className="taste:flex taste:items-center taste:justify-between taste:gap-3 taste:border-b taste:border-border taste:px-4 taste:py-3 taste:sm:px-6">
                    <div className="taste:min-w-0">
                        <div className="taste:flex taste:flex-wrap taste:items-center taste:gap-2">
                            <h2 className="taste:truncate taste:text-base taste:font-semibold taste:text-foreground">
                                {title}
                            </h2>
                            <Badge variant="outline">{variantLabel}</Badge>
                            {truncated ? <Badge variant="warning">Cropped at 12,000 px</Badge> : null}
                        </div>
                        {subtitle ? (
                            <p className="taste:truncate taste:text-xs taste:text-muted-foreground">{subtitle}</p>
                        ) : null}
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close"
                        className="taste:inline-flex taste:size-8 taste:shrink-0 taste:items-center taste:justify-center taste:rounded-md taste:text-muted-foreground taste:transition-colors taste:hover:bg-accent taste:hover:text-foreground taste:focus-visible:outline-none taste:focus-visible:ring-2 taste:focus-visible:ring-ring"
                    >
                        <X className="taste:size-4" />
                    </button>
                </div>

                <div className="taste:flex-1 taste:overflow-y-auto taste:bg-muted/30 taste:p-3 taste:sm:p-6">
                    {imageUrl ? (
                        <img
                            src={imageUrl}
                            alt={`${title} full-page screenshot`}
                            className="taste:mx-auto taste:h-auto taste:w-full taste:max-w-3xl taste:rounded-lg taste:border taste:border-border taste:bg-card taste:shadow-card"
                        />
                    ) : (
                        <div className="taste:flex taste:h-64 taste:items-center taste:justify-center taste:rounded-lg taste:border taste:border-dashed taste:border-border taste:text-sm taste:text-muted-foreground">
                            No full-page capture available for this design yet.
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
