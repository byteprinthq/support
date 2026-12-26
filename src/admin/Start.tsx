import { Button, Card, Dialog, http, toast } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useWords } from '../words';
import { base, type SetName, type Setup } from './api';
import { mark } from '../mark';

/** Sets to begin with. Shown until there are articles or ready answers of one's own; one look, one press. */
export function Start({ setup }: { setup: Setup }) {
    const { t, dir, problem } = useWords();
    const client = useQueryClient();
    const [name, setName] = useState<SetName | null>(null);
    const [busy, setBusy] = useState(false);
    if (setup.articles.length > 0 || setup.replies > 0) return null;
    const add = async () => {
        setBusy(true);
        try {
            await http.post(`${base}/begin/${name}`);
            await client.invalidateQueries({ queryKey: ['support'] });
            toast.success(t('begin.done'));
        } catch (cause) {
            toast.error(problem(cause));
        } finally {
            setBusy(false);
            setName(null);
        }
    };
    const set = name && setup.begin[name];
    return (
        <Card title={t('begin.title')}>
            <p className='supp-soft'>{t('begin.text')}</p>
            <div className='supp-options supp-begin'>
                {(['hosting', 'friends'] as const).map((one) => (
                    <button key={one} type='button' className='supp-option' onClick={() => setName(one)}>
                        <span>
                            <strong>{t(`begin.${one}`)}</strong>
                            <span className='supp-soft'>{t(`begin.${one}_text`)}</span>
                        </span>
                    </button>
                ))}
            </div>
            {name && set && (
                <Dialog open onClose={() => !busy && setName(null)} title={t(`begin.${name}`)} description={t('begin.adds')}>
                    <div ref={mark} dir={dir} className='supp-new'>
                        {(['subjects', 'replies', 'articles'] as const).map(
                            (kind) =>
                                set[kind].length > 0 && (
                                    <div key={kind} className='supp-field'>
                                        <strong>{t({ subjects: 'admin.subjects', replies: 'ready', articles: 'admin.articles' }[kind])}</strong>
                                        <ul className='supp-plain'>
                                            {set[kind].map((some) => (
                                                <li key={some}>{some}</li>
                                            ))}
                                        </ul>
                                    </div>
                                ),
                        )}
                    </div>
                    <Dialog.Footer>
                        <Button.Text disabled={busy} onClick={() => setName(null)}>
                            {t('cancel')}
                        </Button.Text>
                        <Button isLoading={busy} onClick={() => void add()}>
                            {t('begin.add')}
                        </Button>
                    </Dialog.Footer>
                </Dialog>
            )}
        </Card>
    );
}
