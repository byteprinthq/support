import { Button } from '@pterodactyl/sdk';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { get, type Message, pathOf, type Talk, type Writer } from './api';
import { FactsView } from './FactsView';
import { Arrived } from './Files';
import { Markdown } from './markdown';
import { When } from './parts';
import { exactly, useWords } from './words';

/** The conversation, oldest first. What was said earlier is fetched on request. */
export function Messages({ talk, team, writing }: { talk: Talk; team: boolean; writing: Writer[] }) {
    const { t, problem } = useWords();
    const [older, setOlder] = useState<{ messages: Message[]; more: boolean }>({ messages: [], more: talk.more });
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState('');
    const list = useRef<HTMLOListElement>(null);
    const held = useRef<number | null>(null);
    // The newest part moves on while older ones are open: whatever falls out of it is kept here.
    const last = useRef(talk.messages);
    useEffect(() => {
        const ids = new Set(talk.messages.map((one) => one.id));
        const first = talk.messages[0];
        const fallen = first ? last.current.filter((one) => !ids.has(one.id) && one.at <= first.at) : [];
        last.current = talk.messages;
        if (fallen.length) setOlder((now) => ({ ...now, messages: [...now.messages, ...fallen] }));
    }, [talk.messages]);
    // What was in view stays in view when older messages come in above it.
    useLayoutEffect(() => {
        if (held.current === null || !list.current) return;
        (list.current.closest('.supp-scroll') ?? window).scrollBy({ top: list.current.scrollHeight - held.current, behavior: 'instant' });
        held.current = null;
    }, [older]);
    // The newest is what one came for. Later ones come into view only for somebody who is at the end already.
    const newest = talk.messages.at(-1)?.id;
    const begun = useRef(false);
    useLayoutEffect(() => {
        const pane = list.current?.closest('.supp-scroll');
        if (!pane) return;
        const down = () => (pane.scrollTop = pane.scrollHeight);
        if (begun.current && pane.scrollHeight - pane.scrollTop - pane.clientHeight >= 260) return;
        down();
        begun.current = true;
        // Pictures arrive a moment later and push the end away, until somebody scrolls on their own.
        const grows = new ResizeObserver(down);
        if (list.current) grows.observe(list.current);
        const stop = () => grows.disconnect();
        const later = setTimeout(stop, 4000);
        for (const by of ['wheel', 'touchstart', 'keydown', 'pointerdown'] as const) pane.addEventListener(by, stop, { once: true, passive: true });
        return () => {
            clearTimeout(later);
            stop();
            for (const by of ['wheel', 'touchstart', 'keydown', 'pointerdown'] as const) pane.removeEventListener(by, stop);
        };
    }, [newest]);
    const shown = new Set(talk.messages.map((one) => one.id));
    const all = [...older.messages.filter((one) => !shown.has(one.id)), ...talk.messages];
    const earlier = async () => {
        setBusy(true);
        setWrong('');
        try {
            const more = await get<{ messages: Message[]; more: boolean }>(pathOf(talk.id, team), { before: all[0]?.id });
            held.current = list.current?.scrollHeight ?? null;
            setOlder((now) => ({ messages: [...more.messages, ...now.messages], more: more.more }));
        } catch (cause) {
            setWrong(problem(cause));
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className='supp-messages'>
            {older.more && (
                <div className='supp-earlier'>
                    <Button isSecondary size='small' isLoading={busy} onClick={() => void earlier()}>
                        {t('earlier')}
                    </Button>
                    {wrong && (
                        <p role='alert' className='supp-wrong'>
                            {wrong}
                        </p>
                    )}
                </div>
            )}
            <ol ref={list} aria-label={t('conversation')} role='log' aria-live='polite' aria-relevant='additions'>
                {all.map((one) => (
                    <One key={one.id} message={one} team={team} />
                ))}
            </ol>
            <p className='supp-writing' aria-live='polite' data-on={writing.length > 0 || undefined}>
                {writing.length > 0 && (writing.length === 1 ? (writing[0]?.name ? t('writes', { name: writing[0].name }) : t('team_writes')) : t('some_write'))}
            </p>
        </div>
    );
}

function One({ message, team }: { message: Message; team: boolean }) {
    const { t, locale } = useWords();
    const name = message.name ?? t(message.side === 'team' ? 'the_team' : 'gone_person');
    if (message.kind === 'event') {
        const values = Object.fromEntries(Object.entries(message.data ?? {}).map(([key, value]) => [key, key === 'until' ? exactly(String(value), locale) : key === 'level' ? t(`priority.${value}`) : String(value) || t('gone_person')]));
        return (
            <li className='supp-event' data-inner={message.inner || undefined}>
                <span>{t(`event.${message.text}`, { name, ...values })}</span> <When at={message.at} />
            </li>
        );
    }
    return (
        <li className='supp-message' data-side={message.side} data-mine={message.mine || undefined} data-inner={message.inner || undefined}>
            <header>
                <strong>
                    <bdi>{name}</bdi>
                </strong>
                {message.side === 'team' && !message.inner && message.name && <span className='supp-soft'>{t('the_team')}</span>}
                {message.inner && <span className='supp-note-mark'>{t('note_mark')}</span>}
                {message.data?.auto && <span className='supp-soft'>{t('automatic')}</span>}
                {message.data?.through === 'zrzur' && <span className='supp-soft'>{t('through_zrzur')}</span>}
                <When at={message.at} />
            </header>
            {message.kind === 'facts' ? (
                <details className='supp-facts-box' open={team}>
                    <summary>{t('facts.title')}</summary>
                    <FactsView facts={message.data ?? {}} />
                </details>
            ) : (
                message.kind === 'gone' ? <p className='supp-soft'>{t('gone_text')}</p> : message.text && <Markdown text={message.text} />
            )}
            <Arrived files={message.files} />
        </li>
    );
}
