import { Button, Dialog, http, Input, PanelLink, Select, Switch, TextArea, toast } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { type ReactNode, useId, useState } from 'react';
import { base, type Filters, type Numbers as All, numbersQuery, startQuery, type Tools, toolsQuery } from '../api';
import { Pending, Row } from '../parts';
import { exactly, span, useWords } from '../words';
import { mark } from '../mark';

/** A card with one form: what is asked, a way out, and one thing to do. */
function Form({ title, text, action, busy, ready, keep, onClose, onDone, children }: { title: string; text?: string; action: string; busy: boolean; ready: boolean; keep?: boolean; onClose: () => void; onDone: () => void; children: ReactNode }) {
    const { t, dir } = useWords();
    const id = useId();
    return (
        <Dialog open onClose={() => !busy && onClose()} title={title} description={text} preventExternalClose={keep}>
            <form ref={mark}
                id={id}
                dir={dir}
                className='supp-new'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (ready && !busy) onDone();
                }}
            >
                {children}
            </form>
            <Dialog.Footer>
                <Button.Text disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                <Button type='submit' form={id} disabled={!ready} isLoading={busy}>
                    {action}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

/** Out of the way until a moment. The usual moments are one press, any other one is two. */
export function Later({ busy, onClose, onChoose }: { busy: boolean; onClose: () => void; onChoose: (until: string) => void }) {
    const { t, locale } = useWords();
    const field = useId();
    const [own, setOwn] = useState('');
    const now = new Date();
    const at = (days: number) => new Date(now.getFullYear(), now.getMonth(), now.getDate() + days, 9);
    const choices: [string, Date][] = [
        ['hours', new Date(now.getTime() + 3 * 3_600_000)],
        ['tomorrow', at(1)],
        ['monday', at((8 - now.getDay()) % 7 || 7)],
    ];
    const moment = own ? new Date(own) : null;
    const good = moment !== null && moment > now;
    return (
        <Form title={t('later.title')} text={t('later.text')} action={t('later.do')} busy={busy} ready={good} onClose={onClose} onDone={() => moment && onChoose(moment.toISOString())}>
            <div className='supp-options supp-options-long'>
                {choices.map(([name, when]) => (
                    <button key={name} type='button' className='supp-option supp-between' disabled={busy} onClick={() => onChoose(when.toISOString())}>
                        {t(`later.${name}`)}
                        <span className='supp-soft'>{exactly(when.toISOString(), locale)}</span>
                    </button>
                ))}
            </div>
            <Row id={field} label={t('later.own')} error={own && !good ? t('why.later_wrong') : undefined}>
                <Input id={field} type='datetime-local' value={own} onChange={(event) => setOwn(event.currentTarget.value)} />
            </Row>
        </Form>
    );
}

export function TagMany({ tools, manage, busy, onClose, onSave }: { tools: Tools; manage: boolean; busy: boolean; onClose: () => void; onSave: (add: (number | string)[]) => void }) {
    const { t } = useWords();
    const field = useId();
    const [chosen, setChosen] = useState<number[]>([]);
    const [text, setText] = useState('');
    const add = [...chosen, ...(text.trim() ? [text.trim()] : [])];
    return (
        <Form title={t('tags.many')} action={t('save')} busy={busy} ready={add.length > 0} onClose={onClose} onDone={() => onSave(add)}>
            {tools.tags.length > 0 && (
                <Row id={`${field}-tags`} label={t('tags.title')}>
                    <Select id={`${field}-tags`} multiple value={chosen} placeholder={t('tags.choose')} searchPlaceholder={t('search')} emptyMessage={t('nothing')} onChange={(ids) => setChosen(ids.map(Number))} options={tools.tags.map((one) => ({ value: one.id, label: one.name }))} />
                </Row>
            )}
            {manage && (
                <Row id={`${field}-new`} label={t('tags.new')}>
                    <Input id={`${field}-new`} value={text} maxLength={40} onChange={(event) => setText(event.currentTarget.value)} />
                </Row>
            )}
            {!manage && tools.tags.length === 0 && <p>{t('tags.none')}</p>}
        </Form>
    );
}

/** How somebody wants to hear of answers, or of requests for the team. */
export function Notify({ mail, field, zrzur, onClose }: { mail: { on: boolean; wanted: boolean }; field: 'mail' | 'mail_team'; zrzur: boolean; onClose: () => void }) {
    const { t, dir, problem } = useWords();
    const client = useQueryClient();
    const [on, setOn] = useState(mail.wanted);
    const person = field === 'mail';
    const save = async (now: boolean) => {
        setOn(now);
        try {
            await http.put(`${base}/mail`, { [field]: now });
            void client.invalidateQueries({ queryKey: startQuery.queryKey });
        } catch (cause) {
            setOn(!now);
            toast.error(problem(cause));
        }
    };
    return (
        <Dialog open onClose={onClose} title={t('notify.title')} description={t(person ? 'notify.text' : 'notify.text_team')}>
            <div ref={mark} dir={dir} className='supp-new'>
                {zrzur && (
                    <div className='supp-field'>
                        <strong>{t('notify.zrzur')}</strong>
                        <p className='supp-help'>{t(person ? 'notify.zrzur_text' : 'notify.zrzur_team')}</p>
                        <PanelLink destination={{ extension: 'zrzurbot', screen: 'link' }} className='supp-link'>
                            {t('notify.zrzur_go')}
                        </PanelLink>
                    </div>
                )}
                {mail.on ? <Switch checked={on} onChange={(now) => void save(now)} label={t(person ? 'mail_me' : 'mail_team')} description={zrzur ? t('notify.mail_text') : undefined} /> : <p className='supp-soft'>{t('notify.mail_off')}</p>}
            </div>
        </Dialog>
    );
}

/** What the last 30 days say, with the 30 before them beside it: a number alone decides nothing. */
export function Numbers({ onClose }: { onClose: () => void }) {
    const { t, dir } = useWords();
    const { data, error, refetch } = useQuery(numbersQuery);
    return (
        <Dialog open onClose={onClose} title={t('numbers.title')} description={t('numbers.text')}>
            <div ref={mark} dir={dir} className='supp-new'>
                {data ? <Told numbers={data} /> : <Pending error={error} again={() => void refetch()} />}
            </div>
        </Dialog>
    );
}

export function Told({ numbers }: { numbers: All }) {
    const { t, locale } = useWords();
    const say = (count: number) => count.toLocaleString(locale);
    const time = (seconds: number | null) => (seconds === null ? '' : span(seconds, locale));
    const before = (value: string) => t('numbers.before', { value });
    const most = Math.max(1, ...numbers.hours);
    const rated = numbers.ratings.good + numbers.ratings.okay + numbers.ratings.bad;
    if (numbers.new === 0 && numbers.solved === 0) return <p>{t('numbers.none')}</p>;
    const rows: { name: string; value: string; beside?: string }[] = [
        { name: t('numbers.new'), value: say(numbers.new), beside: numbers.new_before > 0 ? before(say(numbers.new_before)) : undefined },
        { name: t('numbers.solved'), value: say(numbers.solved) },
    ];
    if (numbers.first_answer !== null) rows.push({ name: t('numbers.first'), value: time(numbers.first_answer), beside: numbers.first_before === null ? undefined : before(time(numbers.first_before)) });
    if (rated > 0) rows.push({ name: t('numbers.good'), value: new Intl.NumberFormat(locale, { style: 'percent' }).format(numbers.ratings.good / rated), beside: t('numbers.of', { count: rated }) });
    if (numbers.helped > 0) rows.push({ name: t('numbers.helped'), value: say(numbers.helped) });
    const hour = (at: number) => new Intl.DateTimeFormat(locale, { hour: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 0, 1, at)));
    const busiest = t('numbers.hours_most', { hour: hour(numbers.hours.indexOf(most)) });
    return (
        <>
            <dl className='supp-told'>
                {rows.map((row) => (
                    <div key={row.name}>
                        <dt>{row.name}</dt>
                        <dd>
                            {row.value} {row.beside && <span className='supp-soft'>{row.beside}</span>}
                        </dd>
                    </div>
                ))}
            </dl>
            {numbers.subjects.length > 0 && (
                <section>
                    <h3>{t('numbers.subjects')}</h3>
                    <div className='supp-table'>
                        <table>
                            <thead>
                                <tr>
                                    <th scope='col'>{t('numbers.subject')}</th>
                                    <th scope='col'>{t('numbers.count')}</th>
                                    <th scope='col'>{t('numbers.wait')}</th>
                                    <th scope='col'>{t('rate.bad')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {numbers.subjects.map((one) => (
                                    <tr key={one.name}>
                                        <th scope='row'>
                                            <bdi>{one.name}</bdi>
                                        </th>
                                        <td>{say(one.count)}</td>
                                        <td>{time(one.first)}</td>
                                        <td>{one.bad > 0 && say(one.bad)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
            {numbers.new > 0 && (
                <section>
                    <h3>{t('numbers.hours')}</h3>
                    <div className='supp-hours' role='img' aria-label={busiest}>
                        {numbers.hours.map((count, at) => (
                            <span key={at} title={`${hour(at)}: ${say(count)}`} style={{ blockSize: `${Math.max(3, (count / most) * 100)}%` }} data-most={at === numbers.hours.indexOf(most) || undefined} />
                        ))}
                    </div>
                    <p className='supp-help'>{busiest}</p>
                </section>
            )}
        </>
    );
}

const keys = [
    ['j', 'down'],
    ['k', 'up'],
    ['Enter', 'open'],
    ['r', 'answer'],
    ['n', 'note'],
    ['Ctrl+Enter', 'send'],
    ['/', 'search'],
    ['a', 'mine'],
    ['l', 'later'],
    ['s', 'solve'],
    ['x', 'choose'],
    ['u', 'back'],
    ['?', 'keys'],
] as const;

export function Keys({ onClose }: { onClose: () => void }) {
    const { t, dir } = useWords();
    return (
        <Dialog open onClose={onClose} title={t('keys.title')}>
            <dl ref={mark} dir={dir} className='supp-dialog supp-keys'>
                {keys.map(([key, name]) => (
                    <div key={key}>
                        <dt>
                            <kbd>{key}</kbd>
                        </dt>
                        <dd>{t(`keys.${name}`)}</dd>
                    </div>
                ))}
            </dl>
        </Dialog>
    );
}

export function KeepView({ filters, onClose }: { filters: Filters; onClose: () => void }) {
    const { t, problem } = useWords();
    const client = useQueryClient();
    const field = useId();
    const [name, setName] = useState('');
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState('');
    const save = async () => {
        setBusy(true);
        try {
            await http.post(`${base}/team/views`, { name: name.trim(), filters });
            await client.invalidateQueries({ queryKey: toolsQuery.queryKey });
            onClose();
        } catch (cause) {
            setWrong(problem(cause));
            setBusy(false);
        }
    };
    return (
        <Form title={t('view.keep')} text={t('view.text')} action={t('save')} busy={busy} ready={!!name.trim()} onClose={onClose} onDone={() => void save()}>
            <Row id={field} label={t('name')} error={wrong}>
                <Input id={field} value={name} maxLength={60} autoFocus onChange={(event) => setName(event.currentTarget.value)} />
            </Row>
        </Form>
    );
}

export function AnswerMany({ count, tools, busy, onClose, onSend }: { count: number; tools: Tools; busy: boolean; onClose: () => void; onSend: (text: string, then: string) => void }) {
    const { t } = useWords();
    const field = useId();
    const [text, setText] = useState('');
    const [solve, setSolve] = useState(false);
    return (
        <Form title={t('many.answer', { count })} text={t('many.answer_text')} action={t('send')} busy={busy} ready={!!text.trim()} keep={text !== ''} onClose={onClose} onDone={() => onSend(text, solve ? 'solved' : 'waiting')}>
            {tools.replies.length > 0 && <Select value={null} placeholder={t('ready')} searchPlaceholder={t('search')} emptyMessage={t('nothing')} onChange={(id) => setText((now) => now + (tools.replies.find((one) => one.id === Number(id))?.text ?? ''))} options={tools.replies.map((one) => ({ value: one.id, label: one.name }))} />}
            <Row id={field} label={t('your_answer')} help={t('replies.values')}>
                <TextArea id={field} rows={6} maxLength={10_000} value={text} onChange={(event) => setText(event.currentTarget.value)} />
            </Row>
            <Switch checked={solve} onChange={setSolve} label={t('many.and_solve')} />
        </Form>
    );
}
