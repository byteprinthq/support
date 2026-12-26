import { Button, Card, Checkbox, Dialog, http, toast } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useId, useState } from 'react';
import { useWords } from '../words';
import { base, type Member } from './api';
import { Find } from './Find';
import { mark } from '../mark';

const rights = ['answer', 'assign', 'manage'] as const;

export function Members({ members }: { members: Member[] }) {
    const { t, problem, dir, locale } = useWords();
    const client = useQueryClient();
    const [adding, setAdding] = useState(false);
    const [one, setOne] = useState<Member | null>(null);
    const [gone, setGone] = useState<Member | null>(null);
    const [busy, setBusy] = useState(false);
    const run = async (what: () => Promise<unknown>) => {
        setBusy(true);
        try {
            await what();
            await client.invalidateQueries({ queryKey: ['support'] });
            setOne(null);
            setGone(null);
            setAdding(false);
        } catch (cause) {
            toast.error(problem(cause));
        } finally {
            setBusy(false);
        }
    };
    const field = useId();
    return (
        <Card title={t('admin.members')} actions={<Button onClick={() => setAdding(true)}>{t('members.add')}</Button>}>
            <p className='supp-soft'>{t('members.text')}</p>
            {members.length === 0 ? (
                <p className='supp-gone'>{t('members.none')}</p>
            ) : (
                <ul className='supp-rows'>
                    {members.map((some) => (
                        <li key={some.id}>
                            <div className='supp-row-main'>
                                <strong>
                                    <bdi>{some.name}</bdi>
                                </strong>
                                <span className='supp-soft'>{new Intl.ListFormat(locale, { type: 'unit' }).format([t('members.read'), ...rights.filter((right) => some[right]).map((right) => t(`members.${right}`))])}</span>
                            </div>
                            <div className='supp-actions'>
                                <button type='button' className='supp-link' onClick={() => setGone(some)}>
                                    {t('remove')}
                                </button>
                                <button type='button' className='supp-link' onClick={() => setOne(some)}>
                                    {t('change')}
                                </button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {(adding || one) && (
                <Dialog
                    open
                    onClose={() => {
                        if (busy) return;
                        setAdding(false);
                        setOne(null);
                    }}
                    title={one ? one.name : t('members.add')}
                >
                    <div ref={mark} dir={dir} className='supp-new'>
                        {one ? (
                            <ul className='supp-checks supp-in'>
                                <li>
                                    <label htmlFor={`${field}-read`} className='supp-check'>
                                        <Checkbox id={`${field}-read`} checked disabled onChange={() => undefined} />
                                        <span>
                                            {t('members.read')}
                                            <span className='supp-help'>{t('members.read_help')}</span>
                                        </span>
                                    </label>
                                </li>
                                {rights.map((right) => (
                                    <li key={right}>
                                        <label htmlFor={`${field}-${right}`} className='supp-check'>
                                            <Checkbox id={`${field}-${right}`} checked={one[right]} onChange={(on) => setOne({ ...one, [right]: on })} />
                                            <span>
                                                {t(`members.${right}`)}
                                                <span className='supp-help'>{t(`members.${right}_help`)}</span>
                                            </span>
                                        </label>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <Find label={t('members.find')}>
                                {(found) =>
                                    found.admin ? (
                                        <span className='supp-soft'>{t('members.is_admin')}</span>
                                    ) : members.some((some) => some.id === found.id) ? (
                                        <span className='supp-soft'>{t('members.is_in')}</span>
                                    ) : (
                                        <Button isSecondary size='small' onClick={() => setOne({ id: found.id, name: found.name, answer: true, assign: true, manage: false })}>
                                            {t('pick')}
                                        </Button>
                                    )
                                }
                            </Find>
                        )}
                    </div>
                    {one && (
                        <Dialog.Footer>
                            <Button.Text
                                disabled={busy}
                                onClick={() => {
                                    setOne(null);
                                }}
                            >
                                {t(adding ? 'back' : 'cancel')}
                            </Button.Text>
                            <Button isLoading={busy} onClick={() => void run(() => http.put(`${base}/members/${one.id}`, { answer: one.answer, assign: one.assign, manage: one.manage }))}>
                                {t('save')}
                            </Button>
                        </Dialog.Footer>
                    )}
                </Dialog>
            )}
            {gone && (
                <Dialog.Confirm open title={t('members.ask', { name: gone.name })} confirm={t('remove')} pending={busy} onClose={() => setGone(null)} onConfirmed={() => void run(() => http.delete(`${base}/members/${gone.id}`))}>
                    <span ref={mark} className='supp-dialog'>{t('members.ask_text')}</span>
                </Dialog.Confirm>
            )}
        </Card>
    );
}
