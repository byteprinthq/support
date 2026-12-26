import { Button, Dialog, http, Input, TextArea, toast } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { base, toolsQuery } from '../api';
import type { Ready } from '../Composer';
import { Row } from '../parts';
import { useWords } from '../words';
import { mark } from '../mark';

/** Ready answers. Everybody in the team uses them, whoever may manage changes them. */
export function Replies({ replies, manage, onClose }: { replies: Ready[]; manage: boolean; onClose: () => void }) {
    const { t, dir, problem } = useWords();
    const client = useQueryClient();
    const field = useId();
    const [one, setOne] = useState<Partial<Ready> | null>(null);
    const [sure, setSure] = useState<number | null>(null);
    const [busy, setBusy] = useState(false);
    const run = async (what: () => Promise<unknown>) => {
        setBusy(true);
        try {
            await what();
            await client.invalidateQueries({ queryKey: toolsQuery.queryKey });
            setOne(null);
            setSure(null);
        } catch (cause) {
            toast.error(problem(cause));
        } finally {
            setBusy(false);
        }
    };
    const save = () => {
        const values = { name: one?.name?.trim(), text: one?.text?.trim() };
        void run(() => (one?.id ? http.put(`${base}/team/replies/${one.id}`, values) : http.post(`${base}/team/replies`, values)));
    };

    return (
        <Dialog open onClose={() => !busy && onClose()} title={t(one ? (one.id ? 'replies.change' : 'replies.new') : 'ready')} description={one ? undefined : t('replies.text')} preventExternalClose={one !== null}>
            {one ? (
                <form ref={mark}
                    id={field}
                    dir={dir}
                    className='supp-new supp-in'
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (one.name?.trim() && one.text?.trim() && !busy) save();
                    }}
                >
                    <Row id={`${field}-name`} label={t('name')} help={t('replies.name_help')}>
                        <Input id={`${field}-name`} value={one.name ?? ''} maxLength={80} autoFocus onChange={(event) => setOne({ ...one, name: event.currentTarget.value })} />
                    </Row>
                    <Row id={`${field}-text`} label={t('text')} help={t('replies.values')}>
                        <TextArea id={`${field}-text`} rows={8} maxLength={5000} value={one.text ?? ''} onChange={(event) => setOne({ ...one, text: event.currentTarget.value })} />
                    </Row>
                </form>
            ) : replies.length === 0 ? (
                <p ref={mark} dir={dir} className='supp-dialog'>{t(manage ? 'replies.none' : 'replies.none_yet')}</p>
            ) : (
                <ul ref={mark} dir={dir} className='supp-dialog supp-rows'>
                    {replies.map((some) => (
                        <li key={some.id}>
                            <div className='supp-row-main'>
                                <strong>
                                    <bdi>{some.name}</bdi>
                                </strong>
                                <span className='supp-soft supp-clip'>{some.text}</span>
                            </div>
                            {manage && (
                                <div className='supp-actions'>
                                    {sure === some.id ? (
                                        <Button size='small' color='red' isLoading={busy} onClick={() => void run(() => http.delete(`${base}/team/replies/${some.id}`))}>
                                            {t('really')}
                                        </Button>
                                    ) : (
                                        <button type='button' className='supp-link' onClick={() => setSure(some.id)}>
                                            {t('remove')}
                                        </button>
                                    )}
                                    <button type='button' className='supp-link' onClick={() => setOne(some)}>
                                        {t('change')}
                                    </button>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {manage && (
                <Dialog.Footer>
                    {one ? (
                        <>
                            <Button.Text disabled={busy} onClick={() => setOne(null)}>
                                {t('back')}
                            </Button.Text>
                            <Button type='submit' form={field} disabled={!one.name?.trim() || !one.text?.trim()} isLoading={busy}>
                                {t('save')}
                            </Button>
                        </>
                    ) : (
                        <Button onClick={() => setOne({})}>{t('replies.new')}</Button>
                    )}
                </Dialog.Footer>
            )}
        </Dialog>
    );
}
