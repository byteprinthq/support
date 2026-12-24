import { Button, http, Select, TextArea } from '@pterodactyl/sdk';
import { type KeyboardEvent, type ReactNode, useEffect, useId, useRef, useState } from 'react';
import { base, type FileRules, form, once, pathOf, put, type State, type Talk, tell } from './api';
import { readDraft, writeDraft } from './drafts';
import { Attach, Chosen, useFiles } from './Files';
import { failed, hold, HOLD, sendNow, takeBack, useHeld } from './outbox';
import { Tabs } from './parts';
import { useWords } from './words';

export interface Ready {
    id: number;
    name: string;
    text: string;
}

interface Props {
    talk: Talk;
    /** Whose draft it is. */
    person: string;
    team?: boolean;
    rules: FileRules;
    longest: number;
    ready?: Ready[];
    fill?: (text: string) => string;
    more?: ReactNode;
    mode?: 'answer' | 'note';
    onMode?: (mode: 'answer' | 'note') => void;
}

/** Where an answer is written. For the team it can also be a note, and it says what happens to the request afterwards. */
export function Composer({ talk, person, team = false, rules, longest, ready = [], fill, more, mode, onMode }: Props) {
    const { t, problem } = useWords();
    const field = useId();
    const area = useRef<HTMLTextAreaElement>(null);
    const key = `${person}:${team ? 'team' : 'person'}:${talk.id}`;
    const [text, setText] = useState(() => readDraft<string>(key) ?? '');
    const [then, setThen] = useState<State>('waiting');
    const [busy, setBusy] = useState(false);
    const [part, setPart] = useState<number | null>(null);
    const [wrong, setWrong] = useState('');
    const [caret, setCaret] = useState(0);
    const [pick, setPick] = useState(0);
    const [shut, setShut] = useState(false);
    const files = useFiles(rules);
    const token = useRef(once());
    const told = useRef(0);
    const waits = useHeld(talk.id);
    const note = team && mode === 'note';
    // What the newest answer of somebody else was when this one was begun. A newer one is shown before sending.
    const theirs = talk.messages.filter((one) => one.kind === 'text' && !one.inner && !one.mine && one.side === 'team').at(-1);
    const known = useRef(theirs?.id);
    useEffect(() => {
        if (!waits) writeDraft(key, text);
    }, [key, text, waits]);
    useEffect(() => {
        if (!text) known.current = theirs?.id;
    }, [text, theirs?.id]);
    useEffect(() => {
        if (!team) return;
        failed.set(talk.id, (one) => {
            setText(one.text);
            files.put(one.files);
            setThen(one.then);
        });
        return () => void failed.delete(talk.id);
    }, [talk.id, team]);

    // "/word" in front of the caret looks for a ready answer.
    const asked = team && !shut ? /(?:^|\s)\/([^\s/]*)$/.exec(text.slice(0, caret)) : null;
    const offers = asked ? ready.filter((one) => one.name.toLowerCase().includes((asked[1] ?? '').toLowerCase())).slice(0, 6) : [];

    const type = (now: string) => {
        setText(now);
        setWrong('');
        setShut(false);
        setPick(0);
        if (now && Date.now() - told.current > 4000) {
            told.current = Date.now();
            tell(`${pathOf(talk.id, team)}/writing`, team ? { note } : {});
        }
    };
    const send = async () => {
        if (busy || waits) return;
        if (!text.trim() && files.files.length === 0) {
            setWrong(t('why.text_missing'));
            area.current?.focus();
            return;
        }
        if (team && !note && theirs && theirs.id !== known.current) {
            known.current = theirs.id;
            setWrong(t('answered_meanwhile', { name: theirs.name ?? t('the_team') }));
            return;
        }
        setWrong('');
        if (team && !note) {
            hold({ id: talk.id, draft: key, text, files: files.files, note, then, once: token.current }, problem);
            token.current = once();
            setText('');
            files.clear();
            setThen('waiting');
            return;
        }
        setBusy(true);
        try {
            const { data } = await http.post<Talk>(`${base}${pathOf(talk.id, team)}/messages`, form({ text, once: token.current, ...(team ? { note, then } : {}) }, files.files), {
                timeout: 300_000,
                onUploadProgress: ({ loaded, total }) => files.files.length > 0 && total && setPart(Math.round((loaded / total) * 100)),
            });
            token.current = once();
            told.current = 0;
            setText('');
            files.clear();
            put(talk.id, team, data);
            if (note) onMode?.('answer');
            area.current?.focus({ preventScroll: true });
        } catch (cause) {
            setWrong(problem(cause));
        } finally {
            setBusy(false);
            setPart(null);
        }
    };
    const insert = (one: Ready, from: number, to: number) => {
        const filled = fill ? fill(one.text) : one.text;
        type(text.slice(0, from) + filled + text.slice(to));
        requestAnimationFrame(() => {
            area.current?.focus();
            area.current?.setSelectionRange(from + filled.length, from + filled.length);
            setCaret(from + filled.length);
        });
    };
    const choose = (one: Ready) => insert(one, caret - (asked?.[1]?.length ?? 0) - 1, caret);
    const keys = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if (offers.length > 0) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                setPick((now) => (now + (event.key === 'ArrowDown' ? 1 : offers.length - 1)) % offers.length);
                return;
            }
            const one = offers[pick];
            if ((event.key === 'Enter' || event.key === 'Tab') && !event.ctrlKey && !event.metaKey && one) {
                event.preventDefault();
                choose(one);
                return;
            }
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                setShut(true);
                return;
            }
        }
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            void send();
        }
    };

    if (waits)
        return (
            <div className='supp-composer supp-held supp-in' role='status'>
                <p className='supp-held-text'>
                    <strong>{t(waits.sending ? 'held.going' : 'held.title')}</strong>
                    <span className='supp-soft supp-clip'>{waits.text}</span>
                </p>
                {!waits.sending && (
                    <div className='supp-actions'>
                        <Button isSecondary size='small' onClick={() => void sendNow(talk.id, problem)}>
                            {t('held.now')}
                        </Button>
                        <Button
                            size='small'
                            autoFocus
                            onClick={() => {
                                const one = takeBack(talk.id);
                                if (!one) return;
                                setText(one.text);
                                files.put(one.files);
                                setThen(one.then);
                                requestAnimationFrame(() => area.current?.focus());
                            }}
                        >
                            {t('held.undo')}
                        </Button>
                    </div>
                )}
                <span aria-hidden className='supp-held-line' style={{ animationDuration: `${HOLD}ms` }} />
            </div>
        );

    return (
        <form
            className='supp-composer'
            data-note={note || undefined}
            data-drop={files.over || undefined}
            {...files.catches}
            onSubmit={(event) => {
                event.preventDefault();
                void send();
            }}
        >
            {team && onMode && (
                <Tabs
                    small
                    label={t('kind')}
                    value={mode ?? 'answer'}
                    onChange={onMode}
                    choices={[
                        { value: 'answer', label: t('answer') },
                        { value: 'note', label: t('note') },
                    ]}
                />
            )}
            <label htmlFor={field} className='supp-hidden'>
                {t(note ? 'note' : 'your_answer')}
            </label>
            <div className='supp-write-box'>
                <TextArea
                    ref={area}
                    id={field}
                    className='supp-write'
                    rows={team ? 3 : 4}
                    maxLength={longest}
                    value={text}
                    placeholder={t(note ? 'note_hint' : talk.state === 'solved' ? 'answer_solved' : team && ready.length > 0 ? 'answer_hint_ready' : 'answer_hint')}
                    aria-invalid={wrong ? true : undefined}
                    aria-describedby={wrong ? `${field}-wrong` : undefined}
                    aria-controls={offers.length > 0 ? `${field}-offers` : undefined}
                    aria-activedescendant={offers.length > 0 ? `${field}-offer-${pick}` : undefined}
                    onChange={(event) => {
                        setCaret(event.currentTarget.selectionStart);
                        type(event.currentTarget.value);
                    }}
                    onSelect={(event) => setCaret(event.currentTarget.selectionStart)}
                    onKeyDown={keys}
                />
                {offers.length > 0 && (
                    <ul id={`${field}-offers`} role='listbox' aria-label={t('ready')} className='supp-offers supp-in'>
                        {offers.map((one, at) => (
                            <li key={one.id} id={`${field}-offer-${at}`} role='option' aria-selected={at === pick} onPointerDown={(event) => event.preventDefault()} onClick={() => choose(one)}>
                                <bdi>{one.name}</bdi>
                                <span className='supp-soft supp-clip'>{one.text}</span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
            {files.over && <p className='supp-help'>{t('drop')}</p>}
            <Chosen files={files} />
            {wrong && (
                <p id={`${field}-wrong`} role='alert' className='supp-help supp-wrong'>
                    {wrong}
                </p>
            )}
            <div className='supp-composer-foot'>
                <Attach files={files} rules={rules} />
                {more}
                {team && ready.length > 0 && (
                    <div className='supp-ready'>
                        <Select
                            value={null}
                            placeholder={t('ready')}
                            searchPlaceholder={t('search')}
                            emptyMessage={t('nothing')}
                            onChange={(id) => {
                                const one = ready.find((some) => some.id === Number(id));
                                const at = area.current?.selectionStart ?? text.length;
                                if (one) insert(one, at, at);
                            }}
                            options={ready.map((one) => ({ value: one.id, label: one.name }))}
                        />
                    </div>
                )}
                <span className='supp-grow' />
                {team && !note && (
                    <div className='supp-then'>
                        <Select value={then} onChange={(value) => setThen(value as State)} options={(['waiting', 'open', 'solved'] as const).map((one) => ({ value: one, label: t(`then.${one}`) }))} />
                    </div>
                )}
                <Button type='submit' isLoading={busy} title='Ctrl+Enter'>
                    {part !== null && part < 100 ? t('sending', { part }) : t(note ? 'keep_note' : 'send')}
                </Button>
            </div>
        </form>
    );
}
