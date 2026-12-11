import { Link } from '@inertiajs/react';
import { adminUrl } from '@imajiner/admin-sdk';
import { Button, Card, CardContent } from '@imajiner/admin-sdk/ui';

function ProjectsSwipe({ title, description, projectId }: { title: string; description: string; projectId: string }) {
    return (
        <div className="taste:flex taste:min-h-screen taste:flex-col taste:items-center taste:justify-center taste:bg-background taste:p-6">
            <Card className="taste:w-full taste:max-w-xl">
                <CardContent className="taste:flex taste:flex-col taste:gap-4 taste:py-8">
                    <div className="taste:flex taste:items-center taste:justify-between">
                        <h1 className="taste:text-xl taste:font-semibold">{title}</h1>
                        <Button variant="outline" asChild>
                            <Link href={adminUrl(`taste/projects/${projectId}/evaluation`)}>Exit</Link>
                        </Button>
                    </div>
                    <p className="taste:text-sm taste:text-muted-foreground">{description} (project: {projectId})</p>
                </CardContent>
            </Card>
        </div>
    );
}

ProjectsSwipe.bare = true;

export default ProjectsSwipe;
