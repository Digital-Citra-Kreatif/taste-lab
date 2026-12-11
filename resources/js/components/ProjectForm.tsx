import { Link } from '@inertiajs/react';
import {
    Button,
    Card,
    CardContent,
    Input,
    Label,
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
    Tabs,
    TabsContent,
    TabsList,
    TabsTrigger,
    Textarea,
    useUnsavedChanges,
} from '@imajiner/admin-sdk/ui';
import type { ChangeEvent, FormEvent } from 'react';
import { MarkdownPreview } from '@/components/MarkdownPreview.tsx';

export interface ProjectFormValues {
    name: string;
    client_name: string;
    industry: string;
    brief: string;
}

interface ProjectFormProps {
    data: ProjectFormValues;
    errors: Partial<Record<keyof ProjectFormValues, string>>;
    processing: boolean;
    isDirty: boolean;
    industries: Record<string, string>;
    submitLabel: string;
    cancelHref: string;
    onChange: (field: keyof ProjectFormValues, value: string) => void;
    onSubmit: () => void;
}

const UNSPECIFIED_INDUSTRY = '__none';

export function ProjectForm({
    data,
    errors,
    processing,
    isDirty,
    industries,
    submitLabel,
    cancelHref,
    onChange,
    onSubmit,
}: ProjectFormProps) {
    useUnsavedChanges(isDirty, onSubmit);

    const handleSubmit = (event: FormEvent) => {
        event.preventDefault();
        onSubmit();
    };

    return (
        <form onSubmit={handleSubmit} className="taste:flex taste:flex-col taste:gap-6">
            <Card>
                <CardContent className="taste:flex taste:flex-col taste:gap-5 taste:pt-6">
                    <div className="taste:flex taste:flex-col taste:gap-2">
                        <Label htmlFor="project-name">Project name</Label>
                        <Input
                            id="project-name"
                            value={data.name}
                            onChange={(event: ChangeEvent<HTMLInputElement>) => onChange('name', event.target.value)}
                            placeholder="e.g. Kanso Studio Redesign"
                            required
                            aria-invalid={Boolean(errors.name)}
                        />
                        {errors.name && <p className="taste:text-xs taste:text-destructive">{errors.name}</p>}
                    </div>

                    <div className="taste:grid taste:grid-cols-1 taste:gap-4 taste:sm:grid-cols-2">
                        <div className="taste:flex taste:flex-col taste:gap-2">
                            <Label htmlFor="project-client">Client name (optional)</Label>
                            <Input
                                id="project-client"
                                value={data.client_name}
                                onChange={(event: ChangeEvent<HTMLInputElement>) =>
                                    onChange('client_name', event.target.value)
                                }
                                placeholder="e.g. Kanso Architectural Partners"
                                aria-invalid={Boolean(errors.client_name)}
                            />
                            {errors.client_name && (
                                <p className="taste:text-xs taste:text-destructive">{errors.client_name}</p>
                            )}
                        </div>

                        <div className="taste:flex taste:flex-col taste:gap-2">
                            <Label htmlFor="project-industry">Industry (optional)</Label>
                            <Select
                                value={data.industry === '' ? UNSPECIFIED_INDUSTRY : data.industry}
                                onValueChange={(value: string) =>
                                    onChange('industry', value === UNSPECIFIED_INDUSTRY ? '' : value)
                                }
                            >
                                <SelectTrigger id="project-industry" aria-invalid={Boolean(errors.industry)}>
                                    <SelectValue placeholder="Select an industry" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={UNSPECIFIED_INDUSTRY}>Unspecified</SelectItem>
                                    {Object.entries(industries).map(([key, label]) => (
                                        <SelectItem key={key} value={key}>
                                            {label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {errors.industry && <p className="taste:text-xs taste:text-destructive">{errors.industry}</p>}
                        </div>
                    </div>

                    <div className="taste:flex taste:flex-col taste:gap-2">
                        <div className="taste:flex taste:flex-wrap taste:items-baseline taste:justify-between taste:gap-2">
                            <Label htmlFor="project-brief">Brief (Markdown)</Label>
                            <span className="taste:text-xs taste:text-muted-foreground">
                                What is being designed, audience, must-haves, pages wanted
                            </span>
                        </div>

                        <Tabs defaultValue="write" className="taste:w-full">
                            <TabsList>
                                <TabsTrigger value="write">Write</TabsTrigger>
                                <TabsTrigger value="preview">Preview</TabsTrigger>
                            </TabsList>

                            <TabsContent value="write" className="taste:mt-2">
                                <Textarea
                                    id="project-brief"
                                    rows={10}
                                    value={data.brief}
                                    onChange={(event: ChangeEvent<HTMLTextAreaElement>) =>
                                        onChange('brief', event.target.value)
                                    }
                                    placeholder={
                                        '## Goal\nFlagship marketing website.\n\n## Audience\n...\n\n## Pages wanted\n- Home\n- Work\n- About'
                                    }
                                    className="taste:font-mono taste:text-sm"
                                    aria-invalid={Boolean(errors.brief)}
                                />
                            </TabsContent>

                            <TabsContent value="preview" className="taste:mt-2">
                                <div className="taste:min-h-[220px] taste:rounded-lg taste:border taste:border-border taste:bg-muted/20 taste:p-4">
                                    <MarkdownPreview content={data.brief} />
                                </div>
                            </TabsContent>
                        </Tabs>

                        {errors.brief && <p className="taste:text-xs taste:text-destructive">{errors.brief}</p>}
                    </div>
                </CardContent>
            </Card>

            <div className="taste:flex taste:flex-wrap taste:items-center taste:justify-end taste:gap-2">
                <Button type="button" variant="outline" asChild>
                    <Link href={cancelHref}>Cancel</Link>
                </Button>
                <Button type="submit" disabled={processing}>
                    {processing ? 'Saving…' : submitLabel}
                </Button>
            </div>
        </form>
    );
}
