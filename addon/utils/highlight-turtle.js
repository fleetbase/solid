/**
 * Split Turtle into tokens for highlighting: `[{ text, kind }]`, where kind is one of
 * `iri`, `string`, `prefixed`, `keyword`, `comment` or `plain`.
 *
 * The template renders each token as text in a span, so pod content is never parsed as HTML.
 * This is a highlighter, not a parser: anything it does not recognise stays `plain`.
 */
const PATTERN = /(#[^\n]*)|(<[^>\s]*>)|("""[\s\S]*?"""|"(?:[^"\\\n]|\\.)*")|(@prefix|@base|\bPREFIX\b|\bBASE\b|\ba\b(?=\s))|([A-Za-z][\w-]*:[\w.-]*|:[\w.-]+)/g;

const KINDS = ['comment', 'iri', 'string', 'keyword', 'prefixed'];

export default function highlightTurtle(source = '') {
    const tokens = [];
    let last = 0;

    for (const match of source.matchAll(PATTERN)) {
        if (match.index > last) {
            tokens.push({ text: source.slice(last, match.index), kind: 'plain' });
        }
        const group = match.slice(1).findIndex((value) => value !== undefined);
        tokens.push({ text: match[0], kind: KINDS[group] ?? 'plain' });
        last = match.index + match[0].length;
    }

    if (last < source.length) {
        tokens.push({ text: source.slice(last), kind: 'plain' });
    }

    return tokens;
}

/** The class each token kind is drawn with (solid-engine.css colours them from the console's tokens, light and dark). */
export const TOKEN_CLASSES = {
    comment: 'solid-ttl-comment',
    iri: 'solid-ttl-iri',
    string: 'solid-ttl-string',
    keyword: 'solid-ttl-keyword',
    prefixed: 'solid-ttl-prefixed',
    plain: '',
};
