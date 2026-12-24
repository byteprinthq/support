import { Fragment, type ReactNode } from 'react';

/**
 * A small part of Markdown: bold, italic, code, lists, quotes, links. It makes elements and never HTML, so whatever somebody writes stays text.
 * Each line keeps its own order of words (bdi); where it starts is up to the language of the page.
 */
export function Markdown({ text }: { text: string }) {
    return <div className='supp-text'>{blocks(text.split('\n'))}</div>;
}

const bullet = /^\s{0,3}[-*]\s+(.*)$/;
const numbered = /^\s{0,3}(\d{1,9})[.)]\s+(.*)$/;

function blocks(lines: string[], deep = 0): ReactNode[] {
    const out: ReactNode[] = [];
    for (let at = 0; at < lines.length; ) {
        const line = lines[at] ?? '';
        const key = out.length;
        const take = (fits: (line: string) => boolean): string[] => {
            const from = at;
            while (at < lines.length && fits(lines[at] ?? '')) at++;
            return lines.slice(from, at);
        };
        if (/^\s*```/.test(line)) {
            at++;
            const code = take((one) => !/^\s*```\s*$/.test(one));
            at++;
            out.push(
                <pre key={key} dir='ltr' tabIndex={0}>
                    <code>{code.join('\n')}</code>
                </pre>,
            );
        } else if (line.trim() === '') {
            at++;
        } else if (/^\s{0,3}>/.test(line) && deep < 3) {
            out.push(<blockquote key={key}>{blocks(take((one) => /^\s{0,3}>/.test(one)).map((one) => one.replace(/^\s{0,3}> ?/, '')), deep + 1)}</blockquote>);
        } else if (bullet.test(line)) {
            out.push(<ul key={key}>{take((one) => bullet.test(one)).map((one, n) => <li key={n}><bdi>{inline(one.match(bullet)?.[1] ?? '')}</bdi></li>)}</ul>);
        } else if (numbered.test(line)) {
            out.push(
                <ol key={key} start={Number(line.match(numbered)?.[1] ?? 1)}>
                    {take((one) => numbered.test(one)).map((one, n) => (
                        <li key={n}><bdi>{inline(one.match(numbered)?.[2] ?? '')}</bdi></li>
                    ))}
                </ol>,
            );
        } else {
            const first = at;
            const some = take((one) => one.trim() !== '' && (at === first || !(/^\s*```/.test(one) || (deep < 3 && /^\s{0,3}>/.test(one)) || bullet.test(one) || numbered.test(one))));
            out.push(
                <p key={key}>
                    {some.map((one, n) => (
                        <Fragment key={n}>
                            {n > 0 && <br />}
                            <bdi>{inline(one)}</bdi>
                        </Fragment>
                    ))}
                </p>,
            );
        }
    }
    return out;
}

const parts = /(`[^`\n]+`)|(\*\*(?=\S)[^\n]*?\S\*\*)|((?<![\w*])\*(?=[^\s*])[^*\n]*?[^\s*]\*(?![\w*]))|(\[[^\]\n]{1,200}\]\(https?:\/\/[^\s()<>]+\))|(https?:\/\/[^\s<>"'`]+)/;

function inline(text: string, deep = 0): ReactNode[] {
    const out: ReactNode[] = [];
    let rest = text;
    while (rest) {
        const found = deep < 4 ? parts.exec(rest) : null;
        if (!found) {
            out.push(rest);
            break;
        }
        if (found.index) out.push(rest.slice(0, found.index));
        let whole = found[0];
        const key = out.length;
        if (found[1]) out.push(<code key={key}>{whole.slice(1, -1)}</code>);
        else if (found[2]) out.push(<strong key={key}>{inline(whole.slice(2, -2), deep + 1)}</strong>);
        else if (found[3]) out.push(<em key={key}>{inline(whole.slice(1, -1), deep + 1)}</em>);
        else if (found[4]) {
            const [, name = '', address = ''] = /^\[(.*)\]\((.*)\)$/.exec(whole) ?? [];
            out.push(link(key, address, name));
        } else {
            // The full stop after an address belongs to the sentence.
            whole = whole.replace(/[.,;:!?)\]]+$/, '');
            out.push(link(key, whole, whole));
        }
        rest = rest.slice(found.index + whole.length);
    }
    return out;
}

/** A name that hides where a link leads is how people are tricked, so the host stands beside it. */
function link(key: number, address: string, name: string): ReactNode {
    let host: string;
    try {
        host = new URL(address).host;
    } catch {
        return name;
    }
    return (
        <Fragment key={key}>
            <a href={address} target='_blank' rel='noopener noreferrer nofollow ugc'>
                {name}
            </a>
            {!name.includes(host) && <span className='supp-host'> ({host})</span>}
        </Fragment>
    );
}
