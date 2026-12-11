import { Link } from '@inertiajs/react';
import { Button, Card, CardContent, CardDescription, CardHeader, CardTitle } from '@imajiner/admin-sdk/ui';
import { ArrowRight, CheckCircle2, RotateCw } from 'lucide-react';
import type { SwipeConfidenceInfo, SwipeRoundInfo } from '@/types/swipe.ts';

interface ConvergedViewProps {
    confidence: SwipeConfidenceInfo;
    round: SwipeRoundInfo;
    profileUrl: string;
    reopening: boolean;
    onKeepGoing: () => void;
}

export function ConvergedView({
    confidence,
    round,
    profileUrl,
    reopening,
    onKeepGoing,
}: ConvergedViewProps) {
    const title = confidence.converged
        ? 'Your taste profile is ready'
        : confidence.reached_cap
          ? 'Maximum evaluation swipes reached'
          : 'Evaluation session concluded';

    const subtitle = confidence.converged
        ? `The model reached ${confidence.percent}% confidence across ${confidence.settled_groups} of ${confidence.total_core_groups} core dimensions in ${round.total_swipes} swipes.`
        : confidence.reached_cap
          ? `Reached the ${round.max_swipes}-swipe cap (${confidence.percent}% confidence). Unsettled axes will show as unclear on the review board.`
          : `Concluded after ${round.total_swipes} swipes at ${confidence.percent}% confidence.`;

    return (
        <div
            className="taste:flex taste:flex-1 taste:items-center taste:justify-center taste:py-4"
            data-testid="converged-screen"
        >
            <Card className="taste:w-full taste:max-w-lg taste:shadow-card">
                <CardHeader className="taste:gap-2">
                    <div className="taste:flex taste:items-center taste:gap-2 taste:text-sm taste:font-medium taste:text-primary">
                        <CheckCircle2 className="taste:size-4" />
                        <span>Evaluation complete</span>
                    </div>
                    <CardTitle className="taste:text-xl">{title}</CardTitle>
                    <CardDescription>{subtitle}</CardDescription>
                </CardHeader>

                <CardContent className="taste:flex taste:flex-col taste:gap-5">
                    <div className="taste:flex taste:flex-col taste:gap-2">
                        <div className="taste:flex taste:items-center taste:justify-between taste:text-xs">
                            <span className="taste:font-medium taste:text-foreground">Model confidence</span>
                            <span className="taste:tabular-nums taste:text-muted-foreground">{confidence.percent}%</span>
                        </div>
                        <div className="taste:h-2 taste:w-full taste:overflow-hidden taste:rounded-full taste:bg-muted">
                            <div
                                className="taste:h-full taste:bg-primary taste:transition-all"
                                style={{ width: `${confidence.percent}%` }}
                            />
                        </div>
                        {confidence.mixed_taste && (
                            <p className="taste:text-xs taste:text-muted-foreground">
                                Mixed preferences detected — your profile will highlight distinct visual directions.
                            </p>
                        )}
                    </div>

                    <div className="taste:flex taste:flex-col taste:gap-2.5 taste:sm:flex-row">
                        <Button asChild className="taste:flex-1" data-testid="see-profile-button">
                            <Link href={profileUrl}>
                                See my profile
                                <ArrowRight className="taste:size-4" />
                            </Link>
                        </Button>

                        <Button
                            type="button"
                            variant="outline"
                            disabled={reopening}
                            onClick={onKeepGoing}
                            className="taste:flex-1"
                            data-testid="keep-going-button"
                        >
                            <RotateCw className="taste:size-4" />
                            {reopening ? 'Reopening…' : 'Keep going'}
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}
