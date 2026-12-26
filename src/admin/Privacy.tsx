import { Button, Card, Dialog, http, toast } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useWords } from '../words';
import { base, type Found } from './api';
import { Find } from './Find';
import { mark } from '../mark';

/** Somebody asks what is kept about them, or wants it gone. */
export function Privacy() {
    const { t, problem } = useWords();
    const client = useQueryClient();
    const [gone, setGone] = useState<Found | null>(null);
    const [busy, setBusy] = useState(false);
    const fetchAll = async (one: Found) => {
        setBusy(true);
        try {
            const { data } = await http.post<Blob>(`${base}/people/${one.id}/export`, {}, { responseType: 'blob', timeout: 300_000 });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(data);
            link.download = `support-${one.name}.zip`;
            link.click();
            window.setTimeout(() => URL.revokeObjectURL(link.href), 10_000);
        } catch (cause) {
            toast.error(problem(cause));
        } finally {
            setBusy(false);
        }
    };
    const forget = async (one: Found) => {
        setBusy(true);
        try {
            const { data } = await http.delete<{ deleted: number }>(`${base}/people/${one.id}`);
            toast.success(t('privacy.done', { count: data.deleted }));
            void client.invalidateQueries({ queryKey: ['support'] });
            setGone(null);
        } catch (cause) {
            toast.error(problem(cause));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Card title={t('admin.privacy')}>
            <div className='supp-stack'>
                <p className='supp-soft'>{t('privacy.text')}</p>
                <p className='supp-soft'>{t('privacy.log')}</p>
                <Find label={t('members.find')}>
                    {(one) => (
                        <div className='supp-actions'>
                            <span className='supp-soft'>{t('privacy.requests', { count: one.requests })}</span>
                            <Button isSecondary size='small' disabled={busy} onClick={() => void fetchAll(one)}>
                                {t('privacy.export')}
                            </Button>
                            <button type='button' className='supp-quiet-button supp-danger' disabled={busy} onClick={() => setGone(one)}>
                                {t('privacy.delete')}
                            </button>
                        </div>
                    )}
                </Find>
            </div>
            {gone && (
                <Dialog.Confirm open title={t('privacy.ask', { name: gone.name })} confirm={t('privacy.delete')} pending={busy} onClose={() => setGone(null)} onConfirmed={() => void forget(gone)}>
                    <span ref={mark} className='supp-dialog'>{t('privacy.ask_text')}</span>
                </Dialog.Confirm>
            )}
        </Card>
    );
}
