import { Button, Card, Checkbox, Dialog, http, PageContentBlock, PanelLink, Select, TextArea, toast, usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { ChevronLeft } from 'lucide-react';
import { type ReactNode, useEffect, useId, useState } from 'react';
import { AddFacts, type Agreed } from './AddFacts';
import { base, get, once, pathOf, put, type Rating, refreshLists, type Start, startQuery, type Talk, talkQuery, tell, useNews } from './api';
import { Composer } from './Composer';
import { Messages } from './Messages';
import { Away } from './New';
import { Pending, Row, StateOf } from './parts';
import { exactly, span, status, useWords } from './words';
import { mark } from './mark';

export const AccountOne = () => <One />;
export const ServerOne = () => <One server />;

/** One request, seen by the person who asked. */
function One({ server = false }: { server?: boolean }) {
    const words = useWords();
    const { t, dir } = words;
    const { params } = usePanelLocation();
    const go = usePanelNavigate();
    const id = params.request ?? '';
    const start = useQuery(startQuery);
    const talk = useQuery(talkQuery(id, false));
    const here = { params: server ? { id: params.id ?? '' } : undefined };
    const back = { extension: 'support', screen: server ? 'server' : 'mine', ...here };
    const merged = talk.data && 'merged' in talk.data ? talk.data.merged : null;
    useEffect(() => {
        if (merged) void go({ extension: 'support', screen: server ? 'server-one' : 'one', params: { ...here.params, request: merged }, replace: true });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [merged]);
    const shown = talk.data && 'rev' in talk.data ? talk.data : null;
    const gone = status(talk.error) === 404;

    return (
        <PageContentBlock title={shown?.title ?? (t('title') || 'Support')} className='supp-page'>
            <div dir={dir}>
                <PanelLink destination={back} className='supp-back'>
                    <ChevronLeft aria-hidden size={18} />
                    {t('all_requests')}
                </PanelLink>
                {gone ? (
                    <Card>
                        <p className='supp-gone'>{t('why.gone')}</p>
                    </Card>
                ) : !words.ready || !shown || !start.data ? (
                    <Card>
                        <Pending
                            error={talk.error ?? start.error ?? (words.failed ? new Error() : null)}
                            again={() => {
                                words.again();
                                void talk.refetch();
                                void start.refetch();
                            }}
                        />
                    </Card>
                ) : (
                    <Open key={shown.id} talk={shown} start={start.data} onGone={() => void go(back)} />
                )}
            </div>
        </PageContentBlock>
    );
}

/** Marks a conversation as read while it is really looked at. */
export function useSeen(talk: Talk, team: boolean) {
    useEffect(() => {
        const look = () => {
            if (document.visibilityState !== 'visible') return;
            tell(`${pathOf(talk.id, team)}/seen`);
            if (talk.unread) window.setTimeout(refreshLists, 400);
        };
        look();
        document.addEventListener('visibilitychange', look);
        return () => document.removeEventListener('visibilitychange', look);
    }, [talk.id, talk.rev, talk.unread, team]);
}

/** Sends a change and puts the answer into the page. */
export function useChange(id: string, team: boolean) {
    const { problem } = useWords();
    const [busy, setBusy] = useState(false);
    const change = async (method: 'post' | 'put' | 'delete', path: string, body?: unknown): Promise<boolean> => {
        setBusy(true);
        try {
            const { data } = await http.request<Talk>({ method, url: `${base}${pathOf(id, team)}${path}`, data: body });
            put(id, team, data);
            return true;
        } catch (cause) {
            toast.error(problem(cause));
            return false;
        } finally {
            setBusy(false);
        }
    };
    return { busy, change };
}

function Open({ talk, start, onGone }: { talk: Talk; start: Start; onGone: () => void }) {
    const { t } = useWords();
    const { writing } = useNews(talk.id, false, talk.rev);
    const { busy, change } = useChange(talk.id, false);
    const [card, setCard] = useState<'access' | 'people' | 'facts' | 'delete' | null>(null);
    useSeen(talk, false);
    const own = !talk.guest;
    const looking = useLeft(talk.access_until) > 0;
    const solved = talk.state === 'solved';
    const close = () => setCard(null);
    const more = (
        <>
            {talk.may?.facts && !solved && (
                <button type='button' className='supp-quiet-button' onClick={() => setCard('facts')}>
                    {t('facts.add_short')}
                </button>
            )}
        </>
    );

    return (
        <>
            <header className='supp-head'>
                <h1>
                    <bdi>{talk.title}</bdi>
                </h1>
                <p>
                    <StateOf state={talk.state} />
                    <span>{talk.subject}</span>
                    {talk.server && <bdi>{talk.server.name}</bdi>}
                </p>
            </header>
            <div className='supp-two'>
                <Card className='supp-talk'>
                    {own && looking && talk.access_until && <Given until={talk.access_until} busy={busy} onEnd={() => void change('delete', '/access')} />}
                    {talk.answers.length > 0 && <Answers talk={talk} />}
                    <Messages talk={talk} team={false} writing={writing} />
                    {solved && own && (
                        <div className='supp-solved'>
                            <p>{t('solved_text')}</p>
                            <Button isSecondary size='small' disabled={busy} onClick={() => void change('post', '/open')}>
                                {t('open_again')}
                            </Button>
                        </div>
                    )}
                    {solved && talk.may?.rate && <Rate talk={talk} />}
                    {talk.state !== 'solved' && <Next talk={talk} start={start} />}
                    <Composer talk={talk} person={start.person} rules={start.files} longest={start.longest} more={more} />
                </Card>
                {own && (
                    <aside className='supp-side' aria-label={t('actions')}>
                        {!solved && (
                            <Section title={t('is_solved')} text={start.silent_days > 0 && talk.state === 'waiting' ? t('is_solved_text', { count: start.silent_days }) : undefined}>
                                <Button size='small' isSecondary={talk.state !== 'waiting'} isLoading={busy} onClick={() => void change('post', '/solve')}>
                                    {t('solve')}
                                </Button>
                            </Section>
                        )}
                        {talk.server && !solved && talk.may?.access && !looking && (
                            <Section title={t('access.title')} text={t('access.off')}>
                                <Button isSecondary size='small' onClick={() => setCard('access')}>
                                    {t('access.give')}
                                </Button>
                            </Section>
                        )}
                        {talk.may?.guests && (
                            <Section title={t('people.title')} text={talk.guests.length ? talk.guests.join(', ') : t('people.none')}>
                                <Button isSecondary size='small' onClick={() => setCard('people')}>
                                    {t('people.change')}
                                </Button>
                            </Section>
                        )}
                        {talk.may?.delete && (
                            <Section>
                                <button type='button' className='supp-quiet-button supp-danger' onClick={() => setCard('delete')}>
                                    {t('delete.do')}
                                </button>
                            </Section>
                        )}
                    </aside>
                )}
            </div>
            {card === 'access' && <Give most={start.access_hours} name={talk.server?.name ?? ''} busy={busy} onClose={close} onGive={(hours) => void change('post', '/access', { hours }).then((good) => good && close())} />}
            {card === 'people' && <People talk={talk} busy={busy} onClose={close} onSave={(people) => void change('put', '/people', { people }).then((good) => good && close())} />}
            {card === 'facts' && talk.server?.id && <Send server={talk.server.id} busy={busy} onClose={close} onSend={(agreed) => void change('post', '/facts', { ...agreed, once: once() }).then((good) => good && close())} />}
            {card === 'delete' && <Delete id={talk.id} onClose={close} onGone={onGone} />}
        </>
    );
}

/** What happens now, in one sentence: whose turn it is and how long it usually takes. */
function Next({ talk, start }: { talk: Talk; start: Start }) {
    const { t, locale } = useWords();
    if (talk.state === 'waiting') return <p className='supp-next'>{t('turn.you')}</p>;
    if (!start.hours.here) return <Away start={start} />;
    return <p className='supp-next'>{talk.first && start.usual !== null ? t('turn.usual', { time: span(Math.max(60, start.usual), locale) }) : t('turn.team')}</p>;
}

/** Seconds until then, 0 once it is over. The page follows the clock and does not wait for the next answer. */
export function useLeft(until: string | null): number {
    const [now, setNow] = useState(Date.now);
    const left = until === null ? 0 : Math.max(0, new Date(until).getTime() - now);
    useEffect(() => {
        if (left === 0) return;
        const clock = window.setTimeout(() => setNow(Date.now()), Math.min(15_000, left + 50));
        return () => window.clearTimeout(clock);
    }, [left, now]);
    return left / 1000;
}

/** Open access, above everything else: how long it still lasts and the button that ends it. */
function Given({ until, busy, onEnd }: { until: string; busy: boolean; onEnd: () => void }) {
    const { t, locale } = useWords();
    const left = useLeft(until);
    return (
        <div className='supp-given'>
            <p>
                <strong>{t('access.now')}</strong>
                <span className='supp-soft'>{t('access.left', { left: span(left, locale), when: exactly(until, locale) })}</span>
            </p>
            <Button isSecondary size='small' disabled={busy} onClick={onEnd}>
                {t('access.end')}
            </Button>
        </div>
    );
}

export function Section({ title, text, children }: { title?: string; text?: string; children?: ReactNode }) {
    return (
        <section className='supp-section'>
            {title && <h2>{title}</h2>}
            {text && (
                <p className='supp-soft'>
                    <bdi>{text}</bdi>
                </p>
            )}
            {children}
        </section>
    );
}

export function Answers({ talk }: { talk: Talk }) {
    return (
        <dl className='supp-answers'>
            {talk.answers.map((one, at) => (
                <div key={at}>
                    <dt>
                        <bdi>{one.label}</bdi>
                    </dt>
                    <dd>
                        <bdi>{one.value}</bdi>
                    </dd>
                </div>
            ))}
        </dl>
    );
}

function Rate({ talk }: { talk: Talk }) {
    const { t } = useWords();
    const field = useId();
    const { busy, change } = useChange(talk.id, false);
    const [chosen, setChosen] = useState<Rating | null>(talk.rating);
    const [text, setText] = useState(talk.rating_text ?? '');
    const [open, setOpen] = useState(talk.rating === null);
    if (!open)
        return (
            <p className='supp-rated'>
                {t('rate.thanks')}{' '}
                <button type='button' className='supp-link' onClick={() => setOpen(true)}>
                    {t('rate.change')}
                </button>
            </p>
        );
    return (
        <form
            className='supp-rate'
            onSubmit={(event) => {
                event.preventDefault();
                if (chosen) void change('put', '/rating', { rating: chosen, text }).then((good) => good && setOpen(false));
            }}
        >
            <fieldset>
                <legend>{t('rate.title')}</legend>
                <div className='supp-options'>
                    {(['good', 'okay', 'bad'] as const).map((one) => (
                        <label key={one} className='supp-option' data-chosen={chosen === one || undefined}>
                            <input type='radio' name={field} checked={chosen === one} onChange={() => setChosen(one)} />
                            {t(`rate.${one}`)}
                        </label>
                    ))}
                </div>
            </fieldset>
            {chosen && (
                <div className='supp-in supp-field'>
                    <label htmlFor={`${field}-text`} className='supp-help'>
                        {t('rate.text')}
                    </label>
                    <TextArea id={`${field}-text`} rows={2} maxLength={1000} value={text} onChange={(event) => setText(event.currentTarget.value)} />
                    <div>
                        <Button type='submit' size='small' isLoading={busy}>
                            {t('rate.send')}
                        </Button>
                    </div>
                </div>
            )}
        </form>
    );
}

function Give({ most, name, busy, onClose, onGive }: { most: number; name: string; busy: boolean; onClose: () => void; onGive: (hours: number) => void }) {
    const { t, dir, locale } = useWords();
    const field = useId();
    const possible = [...new Set([1, 4, 24, 72, 168, 720].filter((one) => one < most).concat(most))];
    const [hours, setHours] = useState(possible.includes(24) ? 24 : (possible[0] ?? 1));
    const say = (count: number) => new Intl.NumberFormat(locale, { style: 'unit', unit: count % 24 === 0 ? 'day' : 'hour', unitDisplay: 'long' }).format(count % 24 === 0 ? count / 24 : count);
    return (
        <Dialog open onClose={() => !busy && onClose()} title={t('access.ask', { name })}>
            <div ref={mark} dir={dir} className='supp-new'>
                <p>{t('access.what')}</p>
                <ul className='supp-bullets'>
                    <li>{t('access.can')}</li>
                    <li>{t('access.cannot')}</li>
                    <li>{t('access.log')}</li>
                </ul>
                <Row id={field} label={t('access.long')}>
                    <Select id={field} value={hours} onChange={(value) => setHours(Number(value))} options={possible.map((one) => ({ value: one, label: say(one) }))} />
                </Row>
            </div>
            <Dialog.Footer>
                <Button.Text disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                <Button isLoading={busy} onClick={() => onGive(hours)}>
                    {t('access.give')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

function People({ talk, busy, onClose, onSave }: { talk: Talk; busy: boolean; onClose: () => void; onSave: (ids: string[]) => void }) {
    const { t, dir } = useWords();
    const field = useId();
    const { data, error, refetch } = useQuery({ queryKey: ['support', 'people', talk.id], queryFn: async () => (await get<{ people: { id: string; name: string; in: boolean }[] }>(`${pathOf(talk.id, false)}/people`)).people, gcTime: 0 });
    const [chosen, setChosen] = useState<string[] | null>(null);
    const now = chosen ?? data?.filter((one) => one.in).map((one) => one.id) ?? [];
    return (
        <Dialog open onClose={() => !busy && onClose()} title={t('people.change')} description={t('people.text')}>
            <div ref={mark} dir={dir} className='supp-new'>
                {!data ? (
                    <Pending error={error} again={() => void refetch()} />
                ) : data.length === 0 ? (
                    <p>{t('people.nobody')}</p>
                ) : (
                    <ul className='supp-checks'>
                        {data.map((one) => (
                            <li key={one.id}>
                                <label htmlFor={`${field}-${one.id}`} className='supp-check'>
                                    <Checkbox id={`${field}-${one.id}`} checked={now.includes(one.id)} onChange={(on) => setChosen(on ? [...now, one.id] : now.filter((id) => id !== one.id))} />
                                    <bdi>{one.name}</bdi>
                                </label>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
            <Dialog.Footer>
                <Button.Text disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                {!!data?.length && (
                    <Button isLoading={busy} disabled={chosen === null} onClick={() => onSave(now)}>
                        {t('save')}
                    </Button>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}

function Send({ server, busy, onClose, onSend }: { server: string; busy: boolean; onClose: () => void; onSend: (agreed: Agreed) => void }) {
    const { t, dir } = useWords();
    const [agreed, setAgreed] = useState<Agreed | null>(null);
    return (
        <Dialog open onClose={() => !busy && onClose()} title={t('facts.add')} description={t('facts.add_help')}>
            <div ref={mark} dir={dir} className='supp-new'>
                <AddFacts server={server} onChange={setAgreed} />
            </div>
            <Dialog.Footer>
                <Button.Text disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                <Button disabled={!agreed} isLoading={busy} onClick={() => agreed && onSend(agreed)}>
                    {t('send')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

export function Delete({ id, team = false, onClose, onGone }: { id: string; team?: boolean; onClose: () => void; onGone: () => void }) {
    const { t, dir, problem } = useWords();
    const [busy, setBusy] = useState(false);
    const go = async () => {
        setBusy(true);
        try {
            await http.delete(`${base}${pathOf(id, team)}`);
            refreshLists();
            toast.success(t('delete.done'));
            onGone();
        } catch (cause) {
            toast.error(problem(cause));
            setBusy(false);
        }
    };
    return (
        <Dialog open onClose={() => !busy && onClose()} title={t('delete.ask')}>
            <p ref={mark} dir={dir} className='supp-dialog'>{t('delete.text')}</p>
            <Dialog.Footer>
                <Button.Text disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                <Button color='red' isLoading={busy} onClick={() => void go()}>
                    {t('delete.do')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
