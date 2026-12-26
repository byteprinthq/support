import { Button, Dialog, http, Input, Select, Switch, TextArea } from '@pterodactyl/sdk';
import { useEffect, useId, useRef, useState } from 'react';
import { AddFacts, type Agreed } from './AddFacts';
import { base, form, once, type Question, refreshLists, type Start } from './api';
import { readDraft, writeDraft } from './drafts';
import { Attach, Chosen, useFiles } from './Files';
import { Fitting } from './Help';
import { Row } from './parts';
import { refusal, useWords } from './words';
import { mark } from './mark';

interface Draft {
    subject: number | null;
    server: string;
    text: string;
    answers: Record<string, string>;
}

/** A new request, in one card: what it is about, which server, what happened. */
export function New({ start, server, onClose, onDone }: { start: Start; server?: string; onClose: () => void; onDone: (id: string) => void }) {
    const { t, problem, dir } = useWords();
    const field = useId();
    const subjects = start.subjects.filter((one) => !(server ? one.server === 'no' : one.server === 'need' && start.servers.length === 0));
    const key = `${start.person}:new:${server ?? ''}`;
    // What was begun and not sent, even after the browser was closed.
    const [draft] = useState(() => readDraft<Draft>(key));
    const [subjectId, setSubject] = useState<number | null>(subjects.length === 1 ? (subjects[0]?.id ?? null) : (subjects.find((one) => one.id === draft?.subject)?.id ?? null));
    const [chosen, setServer] = useState<string>(server ?? start.servers.find((one) => one.id === draft?.server)?.id ?? (start.servers.length === 1 ? (start.servers[0]?.id ?? '') : ''));
    const [text, setText] = useState(draft?.text ?? '');
    const [answers, setAnswers] = useState<Record<string, string>>(draft?.answers ?? {});
    const [withFacts, setWithFacts] = useState(false);
    const [agreed, setAgreed] = useState<Agreed | null>(null);
    const [wrong, setWrong] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [part, setPart] = useState<number | null>(null);
    const [leaving, setLeaving] = useState(false);
    const [kept, setKept] = useState(true);
    const token = useRef(once());
    const files = useFiles(start.files);
    const subject = subjects.find((one) => one.id === subjectId);
    const about = subject && subject.server !== 'no' ? chosen : '';
    const touched = text.trim() !== '' || files.files.length > 0 || Object.values(answers).some(Boolean);
    useEffect(() => {
        writeDraft(key, text.trim() || Object.values(answers).some(Boolean) ? ({ subject: subjectId, server: chosen, text, answers } satisfies Draft) : null);
    }, [key, subjectId, chosen, text, answers]);
    const right = (key: string) => setWrong(({ [key]: _, '': __, ...rest }) => rest);

    const choose = (id: number) => {
        if (id === subjectId) return;
        setSubject(id);
        setAnswers({});
        setWrong({});
    };
    const send = async () => {
        const found: Record<string, string> = {};
        if (!subject) found.subject = t('why.subject_missing');
        else {
            if (subject.server === 'need' && !about) found.server = t('why.server_missing');
            for (const one of subject.questions) if (one.required && !answers[one.key]?.trim()) found[`answers.${one.key}`] = t('why.answer_missing');
        }
        if (!text.trim()) found.text = t('why.text_missing');
        setWrong(found);
        if (Object.keys(found).length) {
            requestAnimationFrame(() => document.querySelector('.supp-new [data-wrong]')?.scrollIntoView({ block: 'center' }));
            return;
        }
        setBusy(true);
        try {
            const values = { subject: subjectId, server: about || null, text, answers, once: token.current, ...(about && withFacts && agreed ? agreed : {}) };
            const { data } = await http.post<{ id: string }>(`${base}/requests`, form(values, files.files), {
                timeout: 300_000,
                onUploadProgress: ({ loaded, total }) => files.files.length > 0 && total && setPart(Math.round((loaded / total) * 100)),
            });
            writeDraft(key, null);
            refreshLists();
            onDone(data.id);
        } catch (cause) {
            const refused = refusal(cause);
            setWrong({ [refused?.field ?? '']: problem(cause) });
            // What was shown is too old to be sent. Off and on again shows it anew.
            if (refused?.reason === 'facts_old') setWithFacts(false);
            setBusy(false);
            setPart(null);
        }
    };

    return (
        <Dialog open onClose={() => (busy ? undefined : files.files.length > 0 && !leaving ? setLeaving(true) : onClose())} title={t('new')} preventExternalClose={touched}>
            <form
                ref={mark}
                id={field}
                dir={dir}
                className='supp-new'
                noValidate
                data-drop={files.over || undefined}
                {...files.catches}
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!busy) void send();
                }}
            >
                {draft && kept && (
                    <p className='supp-kept'>
                        {t('draft.kept')}{' '}
                        <button
                            type='button'
                            className='supp-link'
                            onClick={() => {
                                setText('');
                                setAnswers({});
                                setKept(false);
                            }}
                        >
                            {t('draft.away')}
                        </button>
                    </p>
                )}
                <Row id={`${field}-subject`} label={t('subject')} help={subject?.help} error={wrong.subject}>
                    {subjects.length <= 6 ? (
                        <div role='radiogroup' aria-label={t('subject')} className='supp-options'>
                            {subjects.map((one) => (
                                <label key={one.id} className='supp-option' data-chosen={one.id === subjectId || undefined}>
                                    <input type='radio' name={`${field}-subject`} checked={one.id === subjectId} onChange={() => choose(one.id)} />
                                    <span>{one.name}</span>
                                </label>
                            ))}
                        </div>
                    ) : (
                        <Select
                            id={`${field}-subject`}
                            value={subjectId}
                            placeholder={t('choose')}
                            searchPlaceholder={t('search')}
                            emptyMessage={t('nothing')}
                            hasError={!!wrong.subject}
                            onChange={(value) => choose(Number(value))}
                            options={subjects.map((one) => ({ value: one.id, label: one.name }))}
                        />
                    )}
                </Row>
                {subject && subject.server !== 'no' && !server && start.servers.length > 0 && (
                    <Row id={`${field}-server`} label={t('server')} error={wrong.server} optional={subject.server === 'may'}>
                        <Select
                            id={`${field}-server`}
                            value={chosen}
                            placeholder={t('choose')}
                            searchPlaceholder={t('search')}
                            emptyMessage={t('nothing')}
                            hasError={!!wrong.server}
                            onChange={(value) => {
                                setServer(String(value));
                                right('server');
                            }}
                            options={[...(subject.server === 'may' ? [{ value: '', label: t('no_server') }] : []), ...start.servers.map((one) => ({ value: one.id, label: one.name }))]}
                        />
                    </Row>
                )}
                {subject?.questions.map((one) => (
                    <Ask
                        key={one.key}
                        id={`${field}-${one.key}`}
                        question={one}
                        value={answers[one.key] ?? ''}
                        error={wrong[`answers.${one.key}`]}
                        onChange={(value) => {
                            setAnswers((now) => ({ ...now, [one.key]: value }));
                            right(`answers.${one.key}`);
                        }}
                    />
                ))}
                <Row id={`${field}-text`} label={t('what')} help={t('what_help')} error={wrong.text}>
                    <TextArea
                        id={`${field}-text`}
                        rows={6}
                        maxLength={start.longest}
                        value={text}
                        aria-describedby={`${field}-text-help`}
                        onChange={(event) => {
                            setText(event.currentTarget.value);
                            right('text');
                        }}
                    />
                </Row>
                {start.articles > 0 && <Fitting text={text} subject={subjectId} onHelped={() => {
                    writeDraft(key, null);
                    onClose();
                }} />}
                {start.files.on && start.files.kinds.length > 0 && (
                    <div className='supp-field'>
                        <Attach files={files} rules={start.files} text={t('attach_long')} />
                        <p className='supp-help'>{files.over ? t('drop') : files.help}</p>
                        <Chosen files={files} />
                        {wrong.files && (
                            <p role='alert' className='supp-help supp-wrong'>
                                {wrong.files}
                            </p>
                        )}
                    </div>
                )}
                {about && (
                    <div className='supp-field'>
                        <Switch checked={withFacts} onChange={setWithFacts} label={t('facts.add')} description={t('facts.add_help')} />
                        {withFacts && <AddFacts key={about} server={about} onChange={setAgreed} />}
                        {wrong.facts && (
                            <p role='alert' className='supp-help supp-wrong'>
                                {wrong.facts}
                            </p>
                        )}
                    </div>
                )}
                {!start.hours.here && <Away start={start} />}
                {wrong[''] && (
                    <p role='alert' className='supp-wrong'>
                        {wrong['']}
                    </p>
                )}
                {leaving && (
                    <p role='alert' className='supp-in'>
                        {t('leave_new')}
                    </p>
                )}
            </form>
            <Dialog.Footer>
                {leaving ? (
                    <>
                        <Button.Text onClick={() => setLeaving(false)}>{t('go_on')}</Button.Text>
                        <Button color='red' onClick={onClose}>
                            {t('throw_away')}
                        </Button>
                    </>
                ) : (
                    <>
                        <Button.Text disabled={busy} onClick={() => (files.files.length > 0 ? setLeaving(true) : onClose())}>
                            {t('cancel')}
                        </Button.Text>
                        <Button type='submit' form={field} isLoading={busy}>
                            {part !== null && part < 100 ? t('sending', { part }) : t('send_request')}
                        </Button>
                    </>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}

function Ask({ id, question, value, error, onChange }: { id: string; question: Question; value: string; error?: string; onChange: (value: string) => void }) {
    const { t } = useWords();
    return (
        <Row id={id} label={question.label} error={error} optional={!question.required}>
            {question.kind === 'choice' ? (
                <Select id={id} value={value} placeholder={t('choose')} searchPlaceholder={t('search')} emptyMessage={t('nothing')} hasError={!!error} onChange={(one) => onChange(String(one))} options={[...(question.required ? [] : [{ value: '', label: t('no_answer') }]), ...question.options.map((one) => ({ value: one, label: one }))]} />
            ) : question.kind === 'text' ? (
                <TextArea id={id} rows={3} maxLength={2000} value={value} onChange={(event) => onChange(event.currentTarget.value)} />
            ) : (
                <Input id={id} maxLength={200} value={value} onChange={(event) => onChange(event.currentTarget.value)} />
            )}
        </Row>
    );
}

/** Nobody is there: when again, in the time of the reader. */
export function Away({ start }: { start: Start }) {
    const { t, locale } = useWords();
    const { next, note } = start.hours;
    return (
        <p className='supp-away'>
            {next ? t('away_until', { when: new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long', hour: 'numeric', minute: '2-digit' }).format(new Date(next)) }) : t('away')}
            {note && <span> {note}</span>}
        </p>
    );
}
