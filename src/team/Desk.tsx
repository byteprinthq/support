import { Button, Card, Checkbox, Dialog, Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyTitle, http, Input, PageContentBlock, PanelLink, Select, toast, usePanelLocation, usePanelNavigate, useShortcut } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { SlidersHorizontal, X } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import { base, type Filters, inboxQuery, type Line, once, type Page, refreshLists, type Rights, type Start, startQuery, type Tools, toolsQuery } from '../api';
import { Pager, Pending, StateOf, Tabs, When } from '../parts';
import { exactly, useWords } from '../words';
import { AnswerMany, KeepView, Keys, Later, Notify, Numbers, TagMany } from './cards';
import { Case } from './Case';
import { Replies } from './Replies';
import { mark } from '../mark';

const plain: Filters = { state: 'open', who: '', subject: null, q: '', sort: 'urgent' };
/** Kept while the panel is open, so that the way back from a request leads to the same place in the same list. */
let kept = { filters: plain, page: 1, top: 0 };
const same = (a: Filters, b: Filters) => (['state', 'who', 'subject', 'q', 'sort', 'tag', 'priority'] as const).every((key) => (a[key] ?? null) === (b[key] ?? null));

const room = window.matchMedia('(min-width: 1100px)');
const useWide = () =>
    useSyncExternalStore(
        (tell) => {
            room.addEventListener('change', tell);
            return () => room.removeEventListener('change', tell);
        },
        () => room.matches,
    );

/** The team's side: list and conversation beside each other where there is room, one after the other on a phone. */
export default function Desk() {
    const words = useWords();
    const { t, dir } = words;
    const { params } = usePanelLocation();
    const start = useQuery(startQuery);
    const tools = useQuery(toolsQuery);
    const wide = useWide();
    const team = start.data?.team;
    return (
        <PageContentBlock title={t('inbox') || 'Support'} className='supp-page supp-desk'>
            <div dir={dir}>
                {!words.ready || !start.data || !team || !tools.data ? (
                    <Card>
                        <Pending
                            error={start.error ?? tools.error ?? (words.failed ? new Error() : null)}
                            again={() => {
                                words.again();
                                void start.refetch();
                                void tools.refetch();
                            }}
                        />
                    </Card>
                ) : (
                    <Both start={start.data} team={team} tools={tools.data} wide={wide} chosen={params.request} />
                )}
            </div>
        </PageContentBlock>
    );
}

function Both({ start, team, tools, wide, chosen }: { start: Start; team: Rights; tools: Tools; wide: boolean; chosen?: string }) {
    const { t } = useWords();
    const go = usePanelNavigate();
    const [filters, setFilters] = useState(kept.filters);
    const [page, setPage] = useState(kept.page);
    const [card, setCard] = useState<'numbers' | 'keys' | 'replies' | 'notify' | null>(null);
    const list = useQuery(inboxQuery(filters, page));
    useEffect(() => {
        kept = { ...kept, filters, page };
    }, [filters, page]);
    // Nobody ever asked. Then there is nothing to filter, to count or to choose.
    const nothing = !tools.any && list.data?.total === 0;
    const lines = list.data?.requests ?? [];
    const at = lines.findIndex((one) => one.id === chosen);
    const open = (line: Line | undefined, replace: boolean) => line && void go({ extension: 'support', screen: 'case', params: { request: line.id }, replace });
    const step = (by: number) => open(lines[at < 0 ? 0 : Math.max(0, Math.min(lines.length - 1, at + by))], !!chosen);
    const back = () => void go({ extension: 'support', screen: 'inbox' });
    useShortcut('j', () => step(1));
    useShortcut('k', () => step(-1));
    useShortcut('?', () => setCard('keys'));

    if (chosen && !wide)
        return (
            <>
                <Case key={chosen} id={chosen} start={start} team={team} tools={tools} onBack={back} />
                {card === 'keys' && <Keys onClose={() => setCard(null)} />}
            </>
        );
    return (
        <>
            <header className='supp-desk-head'>
                <h1>{t('inbox')}</h1>
                <div className='supp-desk-links'>
                    {(['numbers', 'replies', 'notify', 'keys'] as const).map(
                        (one) =>
                            !(nothing && (one === 'numbers' || one === 'keys')) && (
                                <button key={one} type='button' className='supp-quiet-button' data-card={one} onClick={() => setCard(one)}>
                                    {t(`desk.${one}`)}
                                </button>
                            ),
                    )}
                </div>
            </header>
            {nothing ? (
                <Empty className='supp-none'>
                    <EmptyHeader>
                        <EmptyTitle>{t('first.title')}</EmptyTitle>
                        <EmptyDescription>{t(team.admin ? 'first.owner' : 'first.team')}</EmptyDescription>
                    </EmptyHeader>
                    {team.admin && (
                        <EmptyContent>
                            <PanelLink destination={{ extension: 'support', screen: 'admin' }} className='supp-link'>
                                {t('first.setup')}
                            </PanelLink>
                        </EmptyContent>
                    )}
                </Empty>
            ) : (
                <div className='supp-panes'>
                    <List
                        filters={filters}
                        data={list.data}
                        error={list.error}
                        again={() => void list.refetch()}
                        team={team}
                        tools={tools}
                        chosen={chosen}
                        onFilters={(next) => {
                            setFilters(next);
                            setPage(1);
                        }}
                        onPage={setPage}
                    />
                    {wide && <div className='supp-pane'>{chosen ? <Case key={chosen} id={chosen} start={start} team={team} tools={tools} wide onBack={back} onNext={() => (at < 0 ? undefined : open(lines[at + 1] ?? lines[at - 1], true))} /> : <Rest page={list.data} />}</div>}
                </div>
            )}
            {card === 'numbers' && <Numbers onClose={() => setCard(null)} />}
            {card === 'keys' && <Keys onClose={() => setCard(null)} />}
            {card === 'replies' && <Replies replies={tools.replies} manage={team.manage} onClose={() => setCard(null)} />}
            {card === 'notify' && <Notify mail={team.mail} field='mail_team' zrzur={start.zrzur} onClose={() => setCard(null)} />}
        </>
    );
}

/** Beside the list while no request is chosen: what there is to do, in a sentence and not in a row of zeros. */
function Rest({ page }: { page?: Page }) {
    const { t } = useWords();
    const counts = page?.counts;
    return (
        <div className='supp-nothing'>
            {counts && (
                <>
                    <p className='supp-nothing-main'>{counts.open === 0 ? t('sum.none') : t('sum.open', { count: counts.open })}</p>
                    {counts.late > 0 && <p>{t('sum.late', { count: counts.late })}</p>}
                    {counts.nobody > 0 && <p>{t('sum.nobody', { count: counts.nobody })}</p>}
                </>
            )}
        </div>
    );
}

interface ListProps {
    filters: Filters;
    data?: Page;
    error: unknown;
    again: () => void;
    team: Rights;
    tools: Tools;
    chosen?: string;
    onFilters: (next: Filters) => void;
    onPage: (page: number) => void;
}

function List({ filters, data, error, again, team, tools, chosen, onFilters, onPage }: ListProps) {
    const { t, problem } = useWords();
    const client = useQueryClient();
    const [typed, setTyped] = useState(filters.q);
    const [picking, setPicking] = useState(false);
    const [picked, setPicked] = useState<string[]>([]);
    const [more, setMore] = useState(false);
    const [card, setCard] = useState<'view' | 'answer' | 'solve' | 'later' | 'tags' | null>(null);
    const [busy, setBusy] = useState(false);
    const search = useRef<HTMLInputElement>(null);
    const scroller = useRef<HTMLDivElement>(null);
    const lines = data?.requests ?? [];
    const counts = data?.counts;
    const may = team.answer || team.assign;
    const top = () => scroller.current?.scrollTo({ top: 0 });
    const show = (next: Filters) => {
        // A filter that is taken away leaves nothing behind.
        const clean = { ...next };
        if (clean.tag === undefined) delete clean.tag;
        if (clean.priority === undefined) delete clean.priority;
        onFilters(clean);
        setPicked([]);
        top();
    };
    const set = (part: Partial<Filters>) => show({ ...filters, ...part });
    useEffect(() => {
        if (typed.trim() === filters.q) return;
        const later = window.setTimeout(() => set({ q: typed.trim() }), 300);
        return () => window.clearTimeout(later);
    });
    useLayoutEffect(() => {
        const pane = scroller.current;
        if (pane) pane.scrollTop = kept.top;
        return () => {
            if (pane) kept.top = pane.scrollTop;
        };
    }, []);
    useEffect(() => {
        scroller.current?.querySelector('[data-open]')?.scrollIntoView({ block: 'nearest' });
    }, [chosen]);
    const toggle = (id: string) => setPicked((now) => (now.includes(id) ? now.filter((one) => one !== id) : [...now, id]));
    useShortcut(
        'x',
        () => {
            const id = chosen ?? document.activeElement?.closest<HTMLElement>('[data-request]')?.dataset.request;
            setPicking(true);
            if (id) toggle(id);
        },
        { when: may },
    );
    useShortcut('/', (event) => {
        event.preventDefault();
        search.current?.focus();
    });
    const many = async (body: Record<string, unknown>) => {
        setBusy(true);
        try {
            const { data: answer } = await http.post<{ done: number }>(`${base}/team/many`, { ids: picked, once: once(), ...body });
            toast.success(t('many.done', { count: answer.done }));
            setPicked([]);
            setPicking(false);
            setCard(null);
            refreshLists();
            void client.invalidateQueries({ queryKey: ['support', 'talk'] });
            void client.invalidateQueries({ queryKey: toolsQuery.queryKey });
        } catch (cause) {
            toast.error(problem(cause));
        } finally {
            setBusy(false);
        }
    };
    const drop = async (id: number) => {
        try {
            await http.delete(`${base}/team/views/${id}`);
            void client.invalidateQueries({ queryKey: toolsQuery.queryKey });
        } catch (cause) {
            toast.error(problem(cause));
        }
    };
    const extra = (['who', 'subject', 'tag', 'priority'] as const).filter((key) => (filters[key] ?? '') !== '').length;
    const some = !same({ ...filters, state: 'open' }, plain);
    const all = lines.length > 0 && lines.every((one) => picked.includes(one.id));
    const levels = [3, 2, 1, 0].map((one) => ({ value: one, label: t(`priority.${one}`) }));
    const people = tools.people.map((one) => ({ value: one.id, label: one.name }));

    return (
        <Card className='supp-mails'>
            <div className='supp-mails-head'>
                <Tabs small label={t('which')} value={filters.state === 'going' ? 'all' : filters.state} onChange={(state) => set({ state })} choices={(['open', 'waiting', 'later', 'solved', 'all'] as const).map((one) => ({ value: one, label: t(`folder.${one}`), count: one === 'solved' || one === 'all' ? undefined : counts?.[one] }))} />
                <div className='supp-search'>
                    <Input ref={search} type='search' value={typed} maxLength={100} placeholder={t('search_requests')} aria-label={t('search_requests')} onChange={(event) => setTyped(event.currentTarget.value)} />
                    <button type='button' className='supp-quiet-button' aria-expanded={more} aria-label={t('filter')} title={t('filter')} data-on={extra > 0 || undefined} onClick={() => setMore((now) => !now)}>
                        <SlidersHorizontal aria-hidden size={18} />
                        {extra > 0 && <span className='supp-count'>{extra}</span>}
                    </button>
                </div>
                {more && (
                    <div className='supp-filter-row supp-in'>
                        <Select value={filters.who} onChange={(who) => set({ who: String(who) })} searchPlaceholder={t('search')} emptyMessage={t('nothing')} options={[{ value: '', label: t('who.any') }, { value: 'me', label: t('who.me') }, { value: 'nobody', label: t('who.nobody') }, ...tools.people.filter((one) => one.id !== team.id).map((one) => ({ value: String(one.id), label: one.name }))]} />
                        <Select value={filters.subject ?? ''} onChange={(subject) => set({ subject: subject === '' ? null : Number(subject) })} searchPlaceholder={t('search')} emptyMessage={t('nothing')} options={[{ value: '', label: t('any_subject') }, ...tools.subjects.map((one) => ({ value: one.id, label: one.name }))]} />
                        <Select value={filters.priority ?? ''} onChange={(level) => set({ priority: level === '' ? undefined : Number(level) })} options={[{ value: '', label: t('priority.any') }, ...levels]} />
                        {tools.tags.length > 0 && <Select value={filters.tag ?? ''} onChange={(tag) => set({ tag: tag === '' ? undefined : Number(tag) })} searchPlaceholder={t('search')} emptyMessage={t('nothing')} options={[{ value: '', label: t('tags.any') }, ...tools.tags.map((one) => ({ value: one.id, label: one.name }))]} />}
                        <Select value={filters.sort} onChange={(sort) => set({ sort: sort as Filters['sort'] })} options={(['urgent', 'new', 'old'] as const).map((one) => ({ value: one, label: t(`sort.${one}`) }))} />
                    </div>
                )}
                {(tools.views.length > 0 || some) && (
                    <div className='supp-views'>
                        {tools.views.map((one) => (
                            <span key={one.id} className='supp-view' data-chosen={same(one.filters, filters) || undefined}>
                                <button
                                    type='button'
                                    aria-pressed={same(one.filters, filters)}
                                    onClick={() => {
                                        show(one.filters);
                                        setTyped(one.filters.q);
                                    }}
                                >
                                    <bdi>{one.name}</bdi>
                                </button>
                                <button type='button' className='supp-icon-button' aria-label={t('view.remove', { name: one.name })} onClick={() => void drop(one.id)}>
                                    <X aria-hidden size={14} />
                                </button>
                            </span>
                        ))}
                        {some && !tools.views.some((one) => same(one.filters, filters)) && (
                            <button type='button' className='supp-link' onClick={() => setCard('view')}>
                                {t('view.keep')}
                            </button>
                        )}
                        {some && (
                            <button
                                type='button'
                                className='supp-link'
                                onClick={() => {
                                    show({ ...plain, state: filters.state });
                                    setTyped('');
                                }}
                            >
                                {t('view.reset')}
                            </button>
                        )}
                    </div>
                )}
                {may && lines.length > 0 && (
                    <div className='supp-many'>
                        {picking ? (
                            <label className='supp-check'>
                                <Checkbox checked={all} indeterminate={picked.length > 0 && !all} aria-label={t('many.all')} onChange={(on) => setPicked(on ? lines.map((one) => one.id) : [])} />
                                <span aria-live='polite'>{picked.length > 0 ? t('many.chosen', { count: picked.length }) : t('many.all')}</span>
                            </label>
                        ) : (
                            <span className='supp-soft'>{t('many.found', { count: data?.total ?? 0 })}</span>
                        )}
                        <button
                            type='button'
                            className='supp-link'
                            onClick={() => {
                                setPicking(!picking);
                                setPicked([]);
                            }}
                        >
                            {t(picking ? 'many.end' : 'many.start')}
                        </button>
                    </div>
                )}
                {picked.length > 0 && (
                    <div className='supp-many-do supp-in'>
                        {team.assign && <Select value={null} disabled={busy} placeholder={t('assign.to')} searchPlaceholder={t('search')} emptyMessage={t('nothing')} onChange={(to) => void many({ do: 'assign', to: to === '' ? null : Number(to) })} options={[{ value: '', label: t('assign.nobody') }, ...people]} />}
                        {team.answer && <Select value={null} disabled={busy} placeholder={t('priority.title')} onChange={(level) => void many({ do: 'priority', level: Number(level) })} options={levels} />}
                        {team.answer &&
                            (['answer', 'later', 'tags', 'solve'] as const).map((one) => (
                                <Button key={one} isSecondary size='small' disabled={busy} onClick={() => setCard(one)}>
                                    {t({ answer: 'answer', later: 'later.do', tags: 'tags.title', solve: 'solve' }[one])}
                                </Button>
                            ))}
                    </div>
                )}
            </div>
            <div className='supp-mails-list' ref={scroller}>
                {!data ? (
                    <Pending error={error} again={again} />
                ) : lines.length === 0 ? (
                    <div className='supp-nothing'>
                        <p className='supp-nothing-main'>{t(some ? 'none_found' : `none_in.${filters.state === 'going' ? 'all' : filters.state}`)}</p>
                    </div>
                ) : (
                    <ul>
                        {lines.map((one) => (
                            <Mail key={one.id} line={one} open={one.id === chosen} mixed={filters.state === 'all' || filters.state === 'going'} picking={picking} picked={picked.includes(one.id)} onPick={() => toggle(one.id)} />
                        ))}
                    </ul>
                )}
                {data && (
                    <Pager
                        page={data.page}
                        pages={data.pages}
                        onPage={(to) => {
                            onPage(to);
                            setPicked([]);
                            top();
                        }}
                    />
                )}
            </div>
            {card === 'view' && <KeepView filters={filters} onClose={() => setCard(null)} />}
            {card === 'answer' && <AnswerMany count={picked.length} tools={tools} busy={busy} onClose={() => setCard(null)} onSend={(text, then) => void many({ do: 'answer', text, then })} />}
            {card === 'later' && <Later busy={busy} onClose={() => setCard(null)} onChoose={(until) => void many({ do: 'later', until })} />}
            {card === 'tags' && <TagMany tools={tools} manage={team.manage} busy={busy} onClose={() => setCard(null)} onSave={(add) => void many({ do: 'tags', add })} />}
            {card === 'solve' && (
                <Dialog.Confirm open title={t('many.solve', { count: picked.length })} confirm={t('solve')} pending={busy} onClose={() => setCard(null)} onConfirmed={() => void many({ do: 'solve' })}>
                    <span ref={mark} className='supp-dialog'>{t('many.solve_text')}</span>
                </Dialog.Confirm>
            )}
        </Card>
    );
}

function Mail({ line, open, mixed, picking, picked, onPick }: { line: Line; open: boolean; mixed: boolean; picking: boolean; picked: boolean; onPick: () => void }) {
    const { t, locale } = useWords();
    return (
        <li className='supp-mail' data-open={open || undefined} data-picked={picked || undefined} data-unread={line.unread || undefined} data-request={line.id}>
            {picking && (
                <label className='supp-check'>
                    <Checkbox checked={picked} aria-label={t('many.choose', { title: line.title })} onChange={onPick} />
                </label>
            )}
            <PanelLink destination={{ extension: 'support', screen: 'case', params: { request: line.id } }} aria-current={open || undefined}>
                <span className='supp-mail-top'>
                    <bdi>{line.person ?? t('gone_person')}</bdi>
                    <When at={line.at} />
                </span>
                <span className='supp-mail-title'>
                    <bdi>{line.title}</bdi>
                    {line.unread && <span className='supp-hidden'>{t('unread')}</span>}
                </span>
                {line.begins && line.begins !== line.title && (
                    <span className='supp-mail-begins'>
                        <bdi>{line.begins}</bdi>
                    </span>
                )}
                <span className='supp-mail-about'>
                    {mixed && <StateOf state={line.state} team />}
                    {(line.priority ?? 1) > 1 && (
                        <span className='supp-level' data-level={line.priority}>
                            {t(`priority.${line.priority}`)}
                        </span>
                    )}
                    {line.late && <span className='supp-late'>{t('late.short')}</span>}
                    {line.later && <span>{t('later.until', { when: exactly(line.later, locale) })}</span>}
                    {line.server && <bdi>{line.server.name}</bdi>}
                    {line.access && <span>{t('look.open')}</span>}
                    {line.tags?.map((one) => (
                        <bdi key={one.id} className='supp-tag'>
                            {one.name}
                        </bdi>
                    ))}
                    {line.assigned && <bdi>{line.assigned.name}</bdi>}
                </span>
            </PanelLink>
        </li>
    );
}
