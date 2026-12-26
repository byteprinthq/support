import { Button, Card, Dialog, Input } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useDeferredValue, useEffect, useState } from 'react';
import { type Article, get, tell } from './api';
import { Markdown } from './markdown';
import { Pending } from './parts';
import { useWords } from './words';
import { mark } from './mark';

const path = (q?: string, subject?: number | null) => `/help${q !== undefined || subject ? `?${new URLSearchParams({ ...(q === undefined ? {} : { q: q.slice(0, 500) }), ...(subject ? { subject: String(subject) } : {}) }).toString()}` : ''}`;
const useHelp = (q: string | undefined, subject: number | null, enabled: boolean) => useQuery({ queryKey: ['support', 'help', q ?? null, subject], queryFn: async () => (await get<{ articles: Article[] }>(path(q, subject))).articles, staleTime: 300_000, enabled, retry: false });

/** Waits until somebody stops for a moment, so that not every key asks. */
function useCalm(text: string): string {
    const [calm, setCalm] = useState(text);
    useEffect(() => {
        const later = window.setTimeout(() => setCalm(text), 400);
        return () => window.clearTimeout(later);
    }, [text]);
    return calm;
}

/** Help articles of this panel, to look through before asking. */
export function Help() {
    const { t } = useWords();
    const [typed, setTyped] = useState('');
    const [open, setOpen] = useState<Article | null>(null);
    const [all, setAll] = useState(false);
    const words = useDeferredValue(useCalm(typed.trim()));
    const every = useHelp(undefined, null, true);
    const found = useHelp(words, null, words.length > 1);
    const some = words.length > 1 ? (found.data ?? []) : (every.data ?? []);
    const shown = all || words.length > 1 ? some : some.slice(0, 5);
    return (
        <Card className='supp-help-card'>
            <h2>{t('help.title')}</h2>
            {(every.data?.length ?? 0) > 5 && <Input type='search' value={typed} maxLength={200} placeholder={t('help.search')} aria-label={t('help.search')} onChange={(event) => setTyped(event.currentTarget.value)} />}
            {every.data ? (
                <>
                    {shown.length === 0 && !found.isFetching && <p className='supp-soft'>{t('help.none')}</p>}
                    <ul className='supp-articles'>
                        {shown.map((one) => (
                            <li key={one.id}>
                                <button type='button' onClick={() => setOpen(one)}>
                                    <strong>
                                        <bdi>{one.title}</bdi>
                                    </strong>
                                    <span className='supp-soft supp-clip'>{one.begins}</span>
                                </button>
                            </li>
                        ))}
                    </ul>
                    {shown.length < some.length && (
                        <button type='button' className='supp-link' onClick={() => setAll(true)}>
                            {t('help.all', { count: some.length })}
                        </button>
                    )}
                </>
            ) : (
                <Pending error={every.error} again={() => void every.refetch()} />
            )}
            {open && <Read article={open} onClose={() => setOpen(null)} />}
        </Card>
    );
}

/** While somebody writes: help that fits. Quiet, and never in the way of sending. */
export function Fitting({ text, subject, onHelped }: { text: string; subject: number | null; onHelped: () => void }) {
    const { t } = useWords();
    const [open, setOpen] = useState<Article | null>(null);
    const words = useCalm(text.trim());
    const { data } = useHelp(words, subject, words.length > 3 || subject !== null);
    if (!data?.length) return null;
    return (
        <div className='supp-fitting supp-in'>
            <p>{t('help.fits')}</p>
            <ul className='supp-articles'>
                {data.map((one) => (
                    <li key={one.id}>
                        <button type='button' onClick={() => setOpen(one)}>
                            <strong>
                                <bdi>{one.title}</bdi>
                            </strong>
                            <span className='supp-soft supp-clip'>{one.begins}</span>
                        </button>
                    </li>
                ))}
            </ul>
            {open && (
                <Read
                    article={open}
                    onClose={() => setOpen(null)}
                    onHelped={() => {
                        setOpen(null);
                        onHelped();
                    }}
                />
            )}
        </div>
    );
}

function Read({ article, onClose, onHelped }: { article: Article; onClose: () => void; onHelped?: () => void }) {
    const { t, dir } = useWords();
    const { data, error, refetch } = useQuery({ queryKey: ['support', 'article', article.id], queryFn: () => get<Article>(`/help/${article.id}`), staleTime: 300_000 });
    return (
        <Dialog open onClose={onClose} title={article.title}>
            <div ref={mark} dir={dir} className='supp-dialog supp-text'>
                {data ? <Markdown text={data.text ?? ''} /> : <Pending error={error} again={() => void refetch()} />}
            </div>
            {data && (
                <Dialog.Footer>
                    <Button.Text onClick={onClose}>{t(onHelped ? 'help.on' : 'close')}</Button.Text>
                    <Button
                        onClick={() => {
                            tell(`/help/${article.id}/helped`);
                            if (onHelped) onHelped();
                            else onClose();
                        }}
                    >
                        {t('help.solved')}
                    </Button>
                </Dialog.Footer>
            )}
        </Dialog>
    );
}
