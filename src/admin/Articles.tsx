import { Button, Card, Dialog, http, Input, Select, Switch, TextArea, toast } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { ArrowDown, ArrowUp } from 'lucide-react';
import { useId, useState } from 'react';
import { Markdown } from '../markdown';
import { Dot, Row, Tabs } from '../parts';
import { useWords } from '../words';
import { base, fields, type OwnArticle, type Setup, setupQuery } from './api';
import { mark } from '../mark';

const languages = { en: 'English', ar: 'العربية', de: 'Deutsch', fr: 'Français', es: 'Español', ru: 'Русский', 'zh-Hans': '中文' };

/** Help the owner writes once. People find it on their page and while they write a request. */
export function Articles({ setup }: { setup: Setup }) {
    const { t, problem } = useWords();
    const client = useQueryClient();
    const { articles } = setup;
    const [card, setCard] = useState<OwnArticle | 'new' | null>(null);
    const [gone, setGone] = useState<OwnArticle | null>(null);
    const [busy, setBusy] = useState(false);
    const again = () => client.invalidateQueries({ queryKey: ['support'] });
    const run = async (what: () => Promise<unknown>) => {
        setBusy(true);
        try {
            await what();
            await again();
            setGone(null);
        } catch (cause) {
            toast.error(problem(cause));
        } finally {
            setBusy(false);
        }
    };
    const move = (at: number, by: number) => {
        const list = [...articles];
        const [one] = list.splice(at, 1);
        if (!one) return;
        list.splice(at + by, 0, one);
        client.setQueryData(setupQuery.queryKey, (now) => now && { ...now, articles: list });
        void run(() => http.put(`${base}/articles/order`, { ids: list.map((some) => some.id) }));
    };
    return (
        <Card title={t('admin.articles')} actions={<Button onClick={() => setCard('new')}>{t('articles.new')}</Button>}>
            <p className='supp-soft'>{t('articles.text')}</p>
            {articles.length > 0 && (
                <ul className='supp-rows'>
                    {articles.map((one, at) => (
                        <li key={one.id}>
                            <div className='supp-row-main'>
                                <strong>
                                    <bdi>{one.title}</bdi>
                                </strong>
                                <span className='supp-soft supp-item-about'>
                                    <span className='supp-state'>
                                        <Dot tone={one.active ? 'good' : 'quiet'} /> {t(one.active ? 'articles.on' : 'articles.off')}
                                    </span>
                                    {one.language && <bdi>{languages[one.language as keyof typeof languages]}</bdi>}
                                    {one.helped > 0 && <span>{t('articles.helped', { count: one.helped })}</span>}
                                </span>
                            </div>
                            <div className='supp-actions'>
                                <button type='button' className='supp-icon-button' disabled={at === 0 || busy} aria-label={t('subjects.up', { name: one.title })} onClick={() => move(at, -1)}>
                                    <ArrowUp aria-hidden size={18} />
                                </button>
                                <button type='button' className='supp-icon-button' disabled={at === articles.length - 1 || busy} aria-label={t('subjects.down', { name: one.title })} onClick={() => move(at, 1)}>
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
            {card && <Edit article={card === 'new' ? null : card} subjects={setup.subjects} onClose={() => setCard(null)} onSaved={() => void again().then(() => setCard(null))} />}
            {gone && (
                <Dialog.Confirm open title={t('articles.ask', { name: gone.title })} confirm={t('remove')} pending={busy} onClose={() => setGone(null)} onConfirmed={() => void run(() => http.delete(`${base}/articles/${gone.id}`))}>
                    <span ref={mark} className='supp-dialog'>{t('articles.ask_text')}</span>
                </Dialog.Confirm>
            )}
        </Card>
    );
}

function Edit({ article, subjects, onClose, onSaved }: { article: OwnArticle | null; subjects: Setup['subjects']; onClose: () => void; onSaved: () => void }) {
    const { t, dir, problem } = useWords();
    const field = useId();
    const [now, setNow] = useState<Omit<OwnArticle, 'id' | 'helped'>>(article ?? { title: '', text: '', words: '', language: '', subject_id: null, active: true });
    const [view, setView] = useState<'write' | 'look'>('write');
    const [wrong, setWrong] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const set = (more: Partial<OwnArticle>) => setNow((old) => ({ ...old, ...more }));
    const good = now.title.trim() !== '' && now.text.trim() !== '';
    const save = async () => {
        setBusy(true);
        const values = { title: now.title.trim(), text: now.text.trim(), words: now.words.trim(), language: now.language, subject_id: now.subject_id, active: now.active };
        try {
            await (article ? http.put(`${base}/articles/${article.id}`, values) : http.post(`${base}/articles`, values));
            onSaved();
        } catch (cause) {
            const found = fields(cause, t);
            setWrong(Object.keys(found).length ? found : { '': problem(cause) });
            setBusy(false);
        }
    };
    return (
        <Dialog open onClose={() => !busy && onClose()} title={t(article ? 'articles.change' : 'articles.new')} preventExternalClose>
            <form ref={mark}
                id={field}
                dir={dir}
                className='supp-new'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (good && !busy) void save();
                }}
            >
                <Row id={`${field}-title`} label={t('articles.title')} help={t('articles.title_help')} error={wrong.title}>
                    <Input id={`${field}-title`} value={now.title} maxLength={120} autoFocus onChange={(event) => set({ title: event.currentTarget.value })} />
                </Row>
                <Tabs
                    small
                    label={t('articles.body')}
                    value={view}
                    onChange={setView}
                    choices={[
                        { value: 'write', label: t('articles.write') },
                        { value: 'look', label: t('articles.look') },
                    ]}
                />
                {view === 'write' ? (
                    <Row id={`${field}-text`} label={t('articles.body')} help={t('articles.body_help')} error={wrong.text}>
                        <TextArea id={`${field}-text`} rows={10} maxLength={10_000} value={now.text} onChange={(event) => set({ text: event.currentTarget.value })} />
                    </Row>
                ) : (
                    <div className='supp-text supp-look-text'>{now.text.trim() ? <Markdown text={now.text} /> : <p className='supp-soft'>{t('articles.empty')}</p>}</div>
                )}
                <Row id={`${field}-words`} label={t('articles.words')} help={t('articles.words_help')} optional error={wrong.words}>
                    <Input id={`${field}-words`} value={now.words} maxLength={300} onChange={(event) => set({ words: event.currentTarget.value })} />
                </Row>
                <Row id={`${field}-subject`} label={t('subject')} optional error={wrong.subject_id}>
                    <Select id={`${field}-subject`} value={now.subject_id ?? ''} searchPlaceholder={t('search')} emptyMessage={t('nothing')} onChange={(id) => set({ subject_id: id === '' ? null : Number(id) })} options={[{ value: '', label: t('any_subject') }, ...subjects.map((one) => ({ value: one.id, label: one.name }))]} />
                </Row>
                <Row id={`${field}-language`} label={t('articles.language')} error={wrong.language}>
                    <Select id={`${field}-language`} value={now.language} onChange={(language) => set({ language: String(language) })} options={[{ value: '', label: t('articles.all_languages') }, ...Object.entries(languages).map(([value, label]) => ({ value, label }))]} />
                </Row>
                <Switch checked={now.active} onChange={(active) => set({ active })} label={t('articles.active')} />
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
                <Button type='submit' form={field} isLoading={busy} disabled={!good}>
                    {t('save')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
