import { Fragment, type ReactNode } from 'react';

function isSafeUrl(url: string): boolean {
    const trimmed = url.trim();

    return (
        trimmed.startsWith('https://') ||
        trimmed.startsWith('http://') ||
        trimmed.startsWith('/') ||
        trimmed.startsWith('#')
    );
}

function renderInline(text: string): ReactNode[] {
    const tokens: ReactNode[] = [];
    const pattern = /(\*\*[^*]+\*\*|`[^`]+`|\[[^\]]+\]\([^)]+\)|\*[^*]+\*)/g;
    let lastIndex = 0;
    let match: RegExpExecArray | null;
    let key = 0;

    while ((match = pattern.exec(text)) !== null) {
        if (match.index > lastIndex) {
            tokens.push(<Fragment key={key++}>{text.slice(lastIndex, match.index)}</Fragment>);
        }

        const token = match[0];
        if (token.startsWith('**') && token.endsWith('**')) {
            tokens.push(
                <strong key={key++} className="taste:font-semibold taste:text-foreground">
                    {renderInline(token.slice(2, -2))}
                </strong>,
            );
        } else if (token.startsWith('`') && token.endsWith('`')) {
            tokens.push(
                <code
                    key={key++}
                    className="taste:rounded taste:bg-muted taste:px-1.5 taste:py-0.5 taste:font-mono taste:text-xs taste:text-foreground"
                >
                    {token.slice(1, -1)}
                </code>,
            );
        } else if (token.startsWith('[') && token.includes('](') && token.endsWith(')')) {
            const splitAt = token.indexOf('](');
            const label = token.slice(1, splitAt);
            const href = token.slice(splitAt + 2, -1);

            if (isSafeUrl(href)) {
                tokens.push(
                    <a
                        key={key++}
                        href={href}
                        target={href.startsWith('http') ? '_blank' : undefined}
                        rel={href.startsWith('http') ? 'noopener noreferrer' : undefined}
                        className="taste:text-primary taste:underline taste:underline-offset-2"
                    >
                        {label}
                    </a>,
                );
            } else {
                tokens.push(<Fragment key={key++}>{label}</Fragment>);
            }
        } else if (token.startsWith('*') && token.endsWith('*')) {
            tokens.push(
                <em key={key++} className="taste:italic">
                    {renderInline(token.slice(1, -1))}
                </em>,
            );
        }

        lastIndex = pattern.lastIndex;
    }

    if (lastIndex < text.length) {
        tokens.push(<Fragment key={key++}>{text.slice(lastIndex)}</Fragment>);
    }

    return tokens;
}

export function MarkdownPreview({ content }: { content: string | null | undefined }) {
    const raw = (content ?? '').replace(/\r\n/g, '\n').trim();

    if (raw === '') {
        return <p className="taste:text-sm taste:text-muted-foreground">No brief written yet.</p>;
    }

    const lines = raw.split('\n');
    const blocks: ReactNode[] = [];
    let i = 0;
    let blockKey = 0;

    while (i < lines.length) {
        const line = lines[i] ?? '';

        if (line.trim() === '') {
            i++;
            continue;
        }

        if (line.trim().startsWith('```')) {
            const codeLines: string[] = [];
            i++;
            while (i < lines.length && !(lines[i] ?? '').trim().startsWith('```')) {
                codeLines.push(lines[i] ?? '');
                i++;
            }
            i++;
            blocks.push(
                <pre
                    key={blockKey++}
                    className="taste:overflow-x-auto taste:rounded-lg taste:border taste:border-border taste:bg-muted/60 taste:p-3 taste:font-mono taste:text-xs taste:text-foreground"
                >
                    <code>{codeLines.join('\n')}</code>
                </pre>,
            );
            continue;
        }

        const headingMatch = /^(#{1,6})\s+(.+)$/.exec(line.trim());
        if (headingMatch) {
            const level = headingMatch[1]?.length ?? 2;
            const headingText = headingMatch[2] ?? '';
            const sizeClass =
                level === 1
                    ? 'taste:text-lg taste:font-semibold taste:text-foreground'
                    : level === 2
                      ? 'taste:text-base taste:font-semibold taste:text-foreground'
                      : 'taste:text-sm taste:font-semibold taste:text-foreground';

            blocks.push(
                <h3 key={blockKey++} className={`${sizeClass} taste:pt-1`}>
                    {renderInline(headingText)}
                </h3>,
            );
            i++;
            continue;
        }

        if (/^(-{3,}|\*{3,}|_{3,})$/.test(line.trim())) {
            blocks.push(<hr key={blockKey++} className="taste:border-border" />);
            i++;
            continue;
        }

        if (line.trim().startsWith('> ')) {
            const quoteLines: string[] = [];
            while (i < lines.length && (lines[i] ?? '').trim().startsWith('> ')) {
                quoteLines.push((lines[i] ?? '').trim().slice(2));
                i++;
            }
            blocks.push(
                <blockquote
                    key={blockKey++}
                    className="taste:border-l-2 taste:border-border taste:pl-3 taste:text-sm taste:text-muted-foreground"
                >
                    {renderInline(quoteLines.join(' '))}
                </blockquote>,
            );
            continue;
        }

        if (/^[-*+]\s+/.test(line.trim())) {
            const items: string[] = [];
            while (i < lines.length && /^[-*+]\s+/.test((lines[i] ?? '').trim())) {
                items.push((lines[i] ?? '').trim().replace(/^[-*+]\s+/, ''));
                i++;
            }
            blocks.push(
                <ul key={blockKey++} className="taste:list-disc taste:space-y-1 taste:pl-5 taste:text-sm taste:text-foreground/90">
                    {items.map((item, idx) => (
                        <li key={idx}>{renderInline(item)}</li>
                    ))}
                </ul>,
            );
            continue;
        }

        if (/^\d+\.\s+/.test(line.trim())) {
            const items: string[] = [];
            while (i < lines.length && /^\d+\.\s+/.test((lines[i] ?? '').trim())) {
                items.push((lines[i] ?? '').trim().replace(/^\d+\.\s+/, ''));
                i++;
            }
            blocks.push(
                <ol key={blockKey++} className="taste:list-decimal taste:space-y-1 taste:pl-5 taste:text-sm taste:text-foreground/90">
                    {items.map((item, idx) => (
                        <li key={idx}>{renderInline(item)}</li>
                    ))}
                </ol>,
            );
            continue;
        }

        const paragraphLines: string[] = [];
        while (
            i < lines.length &&
            (lines[i] ?? '').trim() !== '' &&
            !/^(#{1,6}\s+|```|> |[-*+]\s+|\d+\.\s+|(-{3,}|\*{3,}|_{3,})$)/.test((lines[i] ?? '').trim())
        ) {
            paragraphLines.push((lines[i] ?? '').trim());
            i++;
        }

        blocks.push(
            <p key={blockKey++} className="taste:text-sm taste:leading-relaxed taste:text-foreground/90">
                {renderInline(paragraphLines.join(' '))}
            </p>,
        );
    }

    return <div className="taste:flex taste:flex-col taste:gap-3">{blocks}</div>;
}
