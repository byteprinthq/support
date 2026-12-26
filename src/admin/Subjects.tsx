import { Button, Card, Dialog, http, Input, NumberInput, Select, Switch, TextArea, toast } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { ArrowDown, ArrowUp } from 'lucide-react';
import { useId, useState } from 'react';
import type { Question } from '../api';
import { Dot, Row } from '../parts';
import { useWords } from '../words';
import { base, fields, type OwnSubject as Subject, type Setup, setupQuery } from './api';
import { mark } from '../mark';

export function Subjects({ setup }: { setup: Setup }) {
    const { subjects } = setup;
    const { t, problem } = useWords();
    const client = useQueryClient();
    const [card, setCard] = useState<Subject | 'new' | null>(null);
    const [gone, setGone] = useState<Subject | null>(null);
    const [busy, setBusy] = useState(false);
    const again = () => client.invalidateQueries({ queryKey: ['support'] });
    const run = async (what: () => Promise<unknown>) => {
        setBusy(true);
        try {
            await what();
            await again();
        } catch (cause) {
            toast.error(problem(cause));
        } finally {
            setBusy(false);
        }
    };
    const move = (at: number, by: number) => {
        const list = [...subjects];
        const [one] = list.splice(at, 1);
        if (!one) return;
        list.splice(at + by, 0, one);
        client.setQueryData(setupQuery.queryKey, (now) => now && { ...now, subjects: list });
        void run(() => http.put(`${base}/subjects/order`, { ids: list.map((some) => some.id) }));
    };
    return (
        <Card title={t('admin.subjects')} actions={<Button onClick={() => setCard('new')}>{t('subjects.new')}</Button>}>
            <p className='supp-soft'>{t('subjects.text')}</p>
            {subjects.length === 0 ? (
                <p className='supp-gone'>{t('subjects.none')}</p>
            ) : (
                <ul className='supp-rows'>
                    {subjects.map((one, at) => (
                        <li key={one.id}>
                            <div className='supp-row-main'>
                                <strong>
                                    <bdi>{one.name}</bdi>
                                </strong>
                                <span className='supp-soft supp-item-about'>
                                    <span className='supp-state'>
                                        <Dot tone={one.active ? 'good' : 'quiet'} /> {t(one.active ? 'subjects.on' : 'subjects.off')}
                                    </span>
                                    <span>{t(`subjects.server_${one.server}`)}</span>
                                    {one.team.length > 0 && <span>{t('subjects.to', { names: setup.team.filter((some) => one.team.includes(some.id)).map((some) => some.name).join(', ') || t('subjects.nobody') })}</span>}
                                    {one.questions.length > 0 && <span>{t('subjects.questions', { count: one.questions.length })}</span>}
                                </span>
                            </div>
                            <div className='supp-actions'>
                                <button type='button' className='supp-icon-button' disabled={at === 0 || busy} aria-label={t('subjects.up', { name: one.name })} onClick={() => move(at, -1)}>
                                    <ArrowUp aria-hidden size={18} />
                                </button>
                                <button type='button' className='supp-icon-button' disabled={at === subjects.length - 1 || busy} aria-label={t('subjects.down', { name: one.name })} onClick={() => move(at, 1)}>
                                    <ArrowDown aria-hidden size={18} />
                                </button>
                                <button type='button' className='supp-link' onClick={() => setGone(one)}>
                                    {t('remove')}
                                </button>
                                <button type='button' className='supp-link' onClick={() => setCard(one)}>
                                    {t('change')}
                                </button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {card && <Edit team={setup.team} subject={card === 'new' ? null : card} onClose={() => setCard(null)} onSaved={() => void again().then(() => setCard(null))} />}
            {gone && (
                <Dialog.Confirm open title={t('subjects.ask', { name: gone.name })} confirm={t('remove')} pending={busy} onClose={() => setGone(null)} onConfirmed={() => void run(() => http.delete(`${base}/subjects/${gone.id}`)).then(() => setGone(null))}>
                    <span ref={mark} className='supp-dialog'>{t('subjects.ask_text')}</span>
                </Dialog.Confirm>
            )}
        </Card>
    );
}

const key = () => Math.random().toString(36).slice(2, 10).padEnd(8, '0');

function Edit({ team, subject, onClose, onSaved }: { team: Setup['team']; subject: Subject | null; onClose: () => void; onSaved: () => void }) {
    const { t, dir, problem } = useWords();
    const field = useId();
    const [name, setName] = useState(subject?.name ?? '');
    const [help, setHelp] = useState(subject?.help ?? '');
    const [server, setServer] = useState<Subject['server']>(subject?.server ?? 'may');
    const [active, setActive] = useState(subject?.active ?? true);
    const [who, setWho] = useState<number[]>(subject?.team ?? []);
    const [turn, setTurn] = useState(subject?.turn ?? false);
    const [target, setTarget] = useState(subject?.target_hours ?? null);
    const [priority, setPriority] = useState(subject?.priority ?? 1);
    const [first, setFirst] = useState(subject?.first ?? '');
    const [questions, setQuestions] = useState<(Question & { typed: string })[]>((subject?.questions ?? []).map((one) => ({ ...one, typed: one.options.join('\n') })));
    const [wrong, setWrong] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const set = (at: number, more: Partial<Question & { typed: string }>) => setQuestions((now) => now.map((one, n) => (n === at ? { ...one, ...more } : one)));
    const save = async () => {
        setBusy(true);
        const values = {
            name: name.trim(),
            help: help.trim(),
            server,
            active,
            team: who,
            turn,
            target_hours: target,
            priority,
            first: first.trim(),
            questions: questions.map(({ typed, ...one }) => ({ ...one, label: one.label.trim(), options: one.kind === 'choice' ? [...new Set(typed.split('\n').map((some) => some.trim()).filter(Boolean))] : [] })),
        };
        try {
            await (subject ? http.put(`${base}/subjects/${subject.id}`, values) : http.post(`${base}/subjects`, values));
            onSaved();
        } catch (cause) {
            const found = fields(cause, t);
            setWrong(Object.keys(found).length ? found : { '': problem(cause) });
            setBusy(false);
        }
    };
    const optionsWrong = (at: number) => Object.entries(wrong).find(([one]) => one.startsWith(`questions.${at}.options`))?.[1];
    return (
        <Dialog open onClose={() => !busy && onClose()} title={t(subject ? 'subjects.change' : 'subjects.new')} preventExternalClose>
            <form ref={mark}
                id={field}
                dir={dir}
                className='supp-new'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!busy) void save();
                }}
            >
                <Row id={`${field}-name`} label={t('name')} help={subject?.preset ? t('subjects.preset') : undefined} error={wrong.name}>
                    <Input id={`${field}-name`} value={name} maxLength={80} autoFocus onChange={(event) => setName(event.currentTarget.value)} />
                </Row>
                <Row id={`${field}-help`} label={t('subjects.help')} optional error={wrong.help}>
                    <Input id={`${field}-help`} value={help} maxLength={300} onChange={(event) => setHelp(event.currentTarget.value)} />
                </Row>
                <Row id={`${field}-server`} label={t('subjects.server')}>
                    <Select id={`${field}-server`} value={server} onChange={(value) => setServer(value as Subject['server'])} options={(['need', 'may', 'no'] as const).map((one) => ({ value: one, label: t(`subjects.server_${one}`) }))} />
                </Row>
                <Switch checked={active} onChange={setActive} label={t('subjects.active')} />
                <h3>{t('subjects.own')}</h3>
                {questions.map((one, at) => (
                    <fieldset key={one.key} className='supp-question supp-in'>
                        <legend className='supp-hidden'>{t('subjects.question_no', { number: at + 1 })}</legend>
                        <Row id={`${field}-${one.key}`} label={t('subjects.question_no', { number: at + 1 })} error={wrong[`questions.${at}.label`]}>
                            <Input id={`${field}-${one.key}`} value={one.label} maxLength={120} onChange={(event) => set(at, { label: event.currentTarget.value })} />
                        </Row>
                        <Row id={`${field}-${one.key}-kind`} label={t('subjects.kind')}>
                            <Select id={`${field}-${one.key}-kind`} value={one.kind} onChange={(value) => set(at, { kind: value as Question['kind'] })} options={(['line', 'text', 'choice'] as const).map((some) => ({ value: some, label: t(`subjects.kind_${some}`) }))} />
                        </Row>
                        {one.kind === 'choice' && (
                            <Row id={`${field}-${one.key}-options`} label={t('subjects.options')} help={t('subjects.options_help')} error={optionsWrong(at)}>
                                <textarea id={`${field}-${one.key}-options`} className='supp-lines' rows={4} value={one.typed} onChange={(event) => set(at, { typed: event.currentTarget.value })} />
                            </Row>
                        )}
                        <div className='supp-actions supp-between'>
                            <Switch checked={one.required} onChange={(required) => set(at, { required })} label={t('subjects.required')} />
                            <button type='button' className='supp-link' onClick={() => setQuestions((now) => now.filter((_, n) => n !== at))}>
                                {t('remove')}
                            </button>
                        </div>
                    </fieldset>
                ))}
                {questions.length < 8 && (
                    <div>
                        <Button isSecondary size='small' onClick={() => setQuestions((now) => [...now, { key: key(), label: '', kind: 'line', options: [], required: false, typed: '' }])}>
                            {t('subjects.add')}
                        </Button>
                    </div>
                )}
                <h3>{t('subjects.after')}</h3>
                <Row id={`${field}-team`} label={t('subjects.team')} help={t('subjects.team_help')} optional error={wrong.team}>
                    <Select id={`${field}-team`} multiple value={who} placeholder={t('subjects.all_team')} searchPlaceholder={t('search')} emptyMessage={t('nothing')} onChange={(ids) => setWho(ids.map(Number))} options={team.map((one) => ({ value: one.id, label: one.name }))} />
                </Row>
                <Switch checked={turn} onChange={setTurn} label={t('subjects.turn')} description={t('subjects.turn_help')} />
                <Row id={`${field}-priority`} label={t('priority.title')}>
                    <Select id={`${field}-priority`} value={priority} onChange={(level) => setPriority(Number(level))} options={[3, 2, 1, 0].map((one) => ({ value: one, label: t(`priority.${one}`) }))} />
                </Row>
                <Row id={`${field}-target`} label={t('subjects.target')} help={t('subjects.target_help')} optional error={wrong.target_hours}>
                    <NumberInput id={`${field}-target`} value={target} min={0} max={720} onValueChange={(value) => setTarget(value ?? null)} />
                </Row>
                <Row id={`${field}-first`} label={t('subjects.first')} help={t('subjects.first_help')} optional error={wrong.first}>
                    <TextArea id={`${field}-first`} rows={4} maxLength={2000} value={first} onChange={(event) => setFirst(event.currentTarget.value)} />
                </Row>
                {wrong[''] && (
                    <p role='alert' className='supp-wrong'>
                        {wrong['']}
                    </p>
                )}
            </form>
            <Dialog.Footer>
                <Button.Text disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                <Button type='submit' form={field} isLoading={busy} disabled={!name.trim()}>
                    {t('save')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
