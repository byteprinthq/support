import { Button, Card, Dialog, http, Input, PanelLink, Select, toast, usePanelNavigate, useShortcut, useSiteSettings } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ChevronLeft, X } from 'lucide-react';
import { useEffect, useId, useState } from 'react';
import { type About, base, get, leave, type Line, pathOf, put, refreshLists, type Rights, type Start, type Talk, talkQuery, type Tools, toolsQuery, useNews } from '../api';
import { Composer } from '../Composer';
import { Messages } from '../Messages';
import { Answers, Delete, Section, useLeft, useSeen } from '../One';
import { Pending, StateOf, Tabs, When } from '../parts';
import { bytes, exactly, span, status, useWords } from '../words';
import { Later } from './cards';
import { Look } from './Look';
import { mark } from '../mark';

interface Props {
    id: string;
    start: Start;
    team: Rights;
    tools: Tools;
    /** Beside the list, with a scroll of its own. */
    wide?: boolean;
    onBack: () => void;
    onNext?: () => void;
}

/** One request, seen by the team. */
export function Case({ id, ...rest }: Props) {
    const { t } = useWords();
    const go = usePanelNavigate();
    const talk = useQuery(talkQuery(id, true));
    const merged = talk.data && 'merged' in talk.data ? talk.data.merged : null;
    useEffect(() => {
        if (merged) void go({ extension: 'support', screen: 'case', params: { request: merged }, replace: true });
    }, [merged, go]);
    const shown = talk.data && 'rev' in talk.data ? talk.data : null;
    return (
        <>
            {!rest.wide && (
                <button type='button' className='supp-back' onClick={rest.onBack}>
                    <ChevronLeft aria-hidden size={18} />
                    {t('inbox')}
                </button>
            )}
            {status(talk.error) === 404 ? <p className='supp-gone'>{t('why.gone')}</p> : !shown ? <Pending error={talk.error} again={() => void talk.refetch()} /> : <Open talk={shown} {...rest} />}
        </>
    );
}

function Open({ talk, start, team, tools, wide, onBack, onNext }: Omit<Props, 'id'> & { talk: Talk }) {
    const { t, locale, problem } = useWords();
    const panel = useSiteSettings().name;
    const client = useQueryClient();
    const { writing, here } = useNews(talk.id, true, talk.rev);
    const [mode, setMode] = useState<'answer' | 'note'>('answer');
    const [view, setView] = useState<'talk' | 'server'>('talk');
    const [card, setCard] = useState<'merge' | 'delete' | 'later' | null>(null);
    const [facts, setFacts] = useState(false);
    const [busy, setBusy] = useState(false);
    useSeen(talk, true);
    // Colleagues see at once that it is free again.
    useEffect(() => () => leave(`${pathOf(talk.id, true)}/here`), [talk.id]);
    const looking = useLeft(talk.access_until) > 0 && team.answer;
    useEffect(() => {
        if (!looking) setView('talk');
    }, [looking]);
    const me = tools.people.find((one) => one.id === team.id);
    const values: Record<string, string> = { name: talk.person ?? '', server: talk.server?.name ?? '-', me: me?.name ?? '', panel };
    const fill = (text: string) => text.replace(/\{(name|server|me|panel)\}/g, (all, one: string) => values[one] ?? all);

    const many = async (body: Record<string, unknown>): Promise<boolean> => {
        setBusy(true);
        try {
            await http.post(`${base}/team/many`, { ids: [talk.id], ...body });
            put(talk.id, true, await get<Talk>(pathOf(talk.id, true)));
            if (body.do === 'tags') void client.invalidateQueries({ queryKey: toolsQuery.queryKey });
            return true;
        } catch (cause) {
            toast.error(problem(cause));
            return false;
        } finally {
            setBusy(false);
        }
    };
    const solve = async () => {
        if (await many({ do: 'solve' })) onNext?.();
    };
    const write = (to: 'answer' | 'note') => (event: KeyboardEvent) => {
        event.preventDefault();
        setView('talk');
        setMode(to);
        requestAnimationFrame(() => document.querySelector<HTMLTextAreaElement>('.supp-write')?.focus());
    };
    const solved = talk.state === 'solved';
    useShortcut('r', write('answer'), { when: team.answer });
    useShortcut('n', write('note'), { when: team.answer });
    useShortcut('a', () => void many({ do: 'assign', to: team.id }), { when: team.assign && !!me && !busy });
    useShortcut('s', () => void solve(), { when: team.answer && !solved && !busy });
    useShortcut('l', () => setCard('later'), { when: team.answer && !solved && !busy });
    useShortcut('u', onBack);
    const levels = [3, 2, 1, 0].map((one) => ({ value: one, label: t(`priority.${one}`) }));

    return (
        <div className='supp-case' data-facts={facts || undefined}>
            <header className='supp-case-head'>
                <div className='supp-case-title'>
                    <h2>
                        <bdi>{talk.title}</bdi>
                    </h2>
                    <p>
                        <StateOf state={talk.state} team />
                        <span>{talk.subject}</span>
                        {talk.later && <span>{t('later.until', { when: exactly(talk.later, locale) })}</span>}
                        {talk.due && !talk.later && <span className={talk.late ? 'supp-late' : undefined}>{t(talk.late ? 'late.since' : 'late.until', { when: exactly(talk.due, locale) })}</span>}
                    </p>
                </div>
                <div className='supp-actions'>
                    {team.assign && me && talk.assigned?.id !== team.id && (
                        <Button isSecondary size='small' disabled={busy} onClick={() => void many({ do: 'assign', to: team.id })}>
                            {t('assign.me')}
                        </Button>
                    )}
                    {team.answer && !solved && (
                        <Button isSecondary size='small' disabled={busy} onClick={() => (talk.later ? void many({ do: 'later', until: null }) : setCard('later'))}>
                            {t(talk.later ? 'later.end' : 'later.do')}
                        </Button>
                    )}
                    {team.answer && (
                        <Button isSecondary size='small' disabled={busy} onClick={() => void (solved ? many({ do: 'open' }) : solve())}>
                            {t(solved ? 'open_again' : 'solve')}
                        </Button>
                    )}
                    <button type='button' className='supp-quiet-button supp-facts-button' aria-expanded={facts} onClick={() => setFacts((now) => !now)}>
                        {t('facts_side')}
                    </button>
                </div>
            </header>
            <div className='supp-case-body'>
                <div className='supp-case-talk'>
                    {looking && (
                        <Tabs
                            small
                            label={t('look.which')}
                            value={view}
                            onChange={setView}
                            choices={[
                                { value: 'talk', label: t('conversation') },
                                { value: 'server', label: t('look.look') },
                            ]}
                        />
                    )}
                    {view === 'server' && looking ? (
                        <div className='supp-scroll'>
                            <Look id={talk.id} />
                        </div>
                    ) : (
                        <Card className='supp-talk'>
                            <div className={wide ? 'supp-scroll' : undefined}>
                                {talk.answers.length > 0 && <Answers talk={talk} />}
                                <Messages talk={talk} team writing={writing} />
                            </div>
                            {here.length > 0 && <p className='supp-here supp-in'>{here.length === 1 ? t('here.one', { name: here[0] ?? '' }) : t('here.some', { names: here.join(', ') })}</p>}
                            {team.answer ? <Composer talk={talk} person={start.person} team rules={start.files} longest={start.longest} ready={tools.replies} fill={fill} mode={mode} onMode={setMode} /> : <p className='supp-soft'>{t('only_read')}</p>}
                        </Card>
                    )}
                </div>
                <aside className='supp-side' aria-label={t('facts_side')}>
                    <Asker talk={talk} />
                    <Section title={t('assign.title')} text={team.assign ? undefined : (talk.assigned?.name ?? t('who.nobody'))}>
                        {team.assign && <Select value={talk.assigned?.id ?? ''} disabled={busy} searchPlaceholder={t('search')} emptyMessage={t('nothing')} onChange={(to) => void many({ do: 'assign', to: to === '' ? null : Number(to) })} options={[{ value: '', label: t('assign.nobody') }, ...tools.people.map((one) => ({ value: one.id, label: one.name }))]} />}
                    </Section>
                    <Section title={t('priority.title')} text={team.answer ? undefined : t(`priority.${talk.priority ?? 1}`)}>
                        {team.answer && <Select value={talk.priority ?? 1} disabled={busy} onChange={(level) => void many({ do: 'priority', level: Number(level) })} options={levels} />}
                    </Section>
                    {(team.answer || !!talk.tags?.length) && <Tagged talk={talk} tools={tools} team={team} busy={busy} onChange={(body) => many({ do: 'tags', ...body })} />}
                    {team.answer && talk.server && !solved && <Section title={t('look.look')} text={looking ? t('look.until', { when: exactly(talk.access_until ?? '', locale) }) : t('look.no')} />}
                    {talk.guests.length > 0 && <Section title={t('people.title')} text={talk.guests.join(', ')} />}
                    {talk.rating && (
                        <Section title={t('rate.said')} text={t(`rate.${talk.rating}`)}>
                            {talk.rating_text && (
                                <p className='supp-quote'>
                                    <bdi>{talk.rating_text}</bdi>
                                </p>
                            )}
                        </Section>
                    )}
                    <Others id={talk.id} />
                    {team.manage && (
                        <Section>
                            <button type='button' className='supp-quiet-button' onClick={() => setCard('merge')}>
                                {t('merge.do')}
                            </button>
                            <button type='button' className='supp-quiet-button supp-danger' onClick={() => setCard('delete')}>
                                {t('delete.do')}
                            </button>
                        </Section>
                    )}
                </aside>
            </div>
            {card === 'merge' && <Merge talk={talk} onClose={() => setCard(null)} />}
            {card === 'delete' && <Delete id={talk.id} team onClose={() => setCard(null)} onGone={onBack} />}
            {card === 'later' && <Later busy={busy} onClose={() => setCard(null)} onChoose={(until) => void many({ do: 'later', until }).then((good) => good && setCard(null))} />}
        </div>
    );
}

const states = ['running', 'offline', 'starting', 'stopping', 'installing', 'install_failed', 'reinstall_failed', 'suspended', 'restoring_backup'];

/** Who asks and about which server. */
function Asker({ talk }: { talk: Talk }) {
    const { t, locale } = useWords();
    const { data } = useQuery({ queryKey: ['support', 'about', talk.id], queryFn: () => get<About>(`${pathOf(talk.id, true)}/about`), staleTime: 20_000, retry: false });
    const server = data?.server;
    const state = server?.state;
    const of = (use: number | undefined, most: number | undefined) => (use === undefined ? null : `${bytes(use, locale)}${most ? ` / ${bytes(most * 1024 * 1024, locale)}` : ''}`);
    const rows: [string, string | null][] = server
        ? [
              [t('facts.egg'), server.egg],
              [t('facts.state'), state ? (states.includes(state.is) ? t(`facts.is.${state.is}`) : state.is) : null],
              [t('facts.uptime'), state?.is === 'running' && state.uptime ? span(state.uptime, locale) : null],
              [t('facts.memory'), of(state?.memory, server.limits?.memory)],
              [t('facts.disk'), of(state?.disk, server.limits?.disk)],
          ]
        : [];
    const name = server?.name ?? talk.server?.name;
    return (
        <>
            <Section title={talk.person ?? t('gone_person')}>
                {data && (
                    <p className='supp-soft'>
                        {data.since && t('about_person.since', { when: new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric' }).format(new Date(data.since)) })} {t('about_person.asked', { count: data.requests })}
                    </p>
                )}
            </Section>
            {name && (
                <Section title={name}>
                    {rows.length > 0 && (
                        <dl className='supp-short'>
                            {rows.map(
                                ([what, value]) =>
                                    value && (
                                        <div key={what}>
                                            <dt>{what}</dt>
                                            <dd>
                                                <bdi>{value}</bdi>
                                            </dd>
                                        </div>
                                    ),
                            )}
                        </dl>
                    )}
                </Section>
            )}
            {!!data?.others.length && (
                <Section title={t('about_person.others')}>
                    <ul className='supp-others'>
                        {data.others.map((one) => (
                            <li key={one.id}>
                                <bdi>{one.name}</bdi>
                                {one.suspended && <span className='supp-soft'>{t('facts.is.suspended')}</span>}
                            </li>
                        ))}
                    </ul>
                </Section>
            )}
        </>
    );
}

/** Words of the team for sorting. Whoever may manage writes new ones here. */
function Tagged({ talk, tools, team, busy, onChange }: { talk: Talk; tools: Tools; team: Rights; busy: boolean; onChange: (body: { add?: (number | string)[]; remove?: number[] }) => Promise<boolean> }) {
    const { t } = useWords();
    const field = useId();
    const [text, setText] = useState('');
    const has = talk.tags ?? [];
    const free = tools.tags.filter((one) => !has.some((some) => some.id === one.id));
    return (
        <Section title={t('tags.title')}>
            {has.length > 0 && (
                <ul className='supp-tags'>
                    {has.map((one) => (
                        <li key={one.id} className='supp-tag'>
                            <bdi>{one.name}</bdi>
                            {team.answer && (
                                <button type='button' className='supp-icon-button' disabled={busy} aria-label={t('tags.remove', { name: one.name })} onClick={() => void onChange({ remove: [one.id] })}>
                                    <X aria-hidden size={14} />
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {team.answer && team.manage && (
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (text.trim() && !busy) void onChange({ add: [text.trim()] }).then((good) => good && setText(''));
                    }}
                >
                    <Input value={text} maxLength={40} list={field} placeholder={t('tags.add')} aria-label={t('tags.add')} onChange={(event) => setText(event.currentTarget.value)} />
                    <datalist id={field}>
                        {free.map((one) => (
                            <option key={one.id} value={one.name} />
                        ))}
                    </datalist>
                </form>
            )}
            {team.answer && !team.manage && free.length > 0 && <Select value={null} disabled={busy} placeholder={t('tags.add')} searchPlaceholder={t('search')} emptyMessage={t('nothing')} onChange={(id) => void onChange({ add: [Number(id)] })} options={free.map((one) => ({ value: one.id, label: one.name }))} />}
            {team.answer && !team.manage && free.length === 0 && has.length === 0 && <p className='supp-soft'>{t('tags.none')}</p>}
        </Section>
    );
}

const othersOf = (id: string) => ({ queryKey: ['support', 'others', id], queryFn: async () => (await get<{ requests: Line[] }>(`${pathOf(id, true)}/others`)).requests, staleTime: 30_000 });

/** What else this person asked. */
function Others({ id }: { id: string }) {
    const { t } = useWords();
    const { data } = useQuery(othersOf(id));
    return data?.length ? (
        <Section title={t('others')}>
            <ul className='supp-others'>
                {data.slice(0, 5).map((one) => (
                    <li key={one.id}>
                        <PanelLink destination={{ extension: 'support', screen: 'case', params: { request: one.id } }} className='supp-link'>
                            <bdi>{one.title}</bdi>
                        </PanelLink>
                        <span className='supp-soft'>
                            <StateOf state={one.state} team /> <When at={one.at} />
                        </span>
                    </li>
                ))}
            </ul>
        </Section>
    ) : null;
}

function Merge({ talk, onClose }: { talk: Talk; onClose: () => void }) {
    const { t, dir, problem } = useWords();
    const go = usePanelNavigate();
    const { data, error, refetch } = useQuery(othersOf(talk.id));
    const [into, setInto] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const merge = async () => {
        setBusy(true);
        try {
            const { data: now } = await http.post<Talk>(`${base}${pathOf(talk.id, true)}/merge`, { into });
            put(now.id, true, now);
            refreshLists();
            void go({ extension: 'support', screen: 'case', params: { request: now.id }, replace: true });
        } catch (cause) {
            toast.error(problem(cause));
            setBusy(false);
        }
    };
    return (
        <Dialog open onClose={() => !busy && onClose()} title={t('merge.title')} description={t('merge.text')}>
            <div ref={mark} dir={dir} className='supp-new'>
                {!data ? (
                    <Pending error={error} again={() => void refetch()} />
                ) : data.length === 0 ? (
                    <p>{t('merge.none')}</p>
                ) : (
                    <div role='radiogroup' aria-label={t('merge.title')} className='supp-options supp-options-long'>
                        {data.map((one) => (
                            <label key={one.id} className='supp-option' data-chosen={into === one.id || undefined}>
                                <input type='radio' name='supp-merge' checked={into === one.id} onChange={() => setInto(one.id)} />
                                <span>
                                    <bdi>{one.title}</bdi>
                                    <span className='supp-soft'>
                                        <StateOf state={one.state} team /> <When at={one.at} />
                                    </span>
                                </span>
                            </label>
                        ))}
                    </div>
                )}
            </div>
            <Dialog.Footer>
                <Button.Text disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                {!!data?.length && (
                    <Button disabled={!into} isLoading={busy} onClick={() => void merge()}>
                        {t('merge.go')}
                    </Button>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}
