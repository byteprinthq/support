import { Button, Card } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { ChevronLeft, File, Folder as FolderSign } from 'lucide-react';
import { useState } from 'react';
import { type Folder, get, pathOf, type Seen } from '../api';
import { FactsView } from '../FactsView';
import { Pending, Tabs } from '../parts';
import { bytes, useWords } from '../words';
import { useAddress, useStep } from '../step';

/** The look into the server the person allowed. Nothing can be changed here. */
export function Look({ id }: { id: string }) {
    const { t } = useWords();
    const [what, setWhat] = useState<'server' | 'files'>('server');
    const { data, error, refetch } = useQuery({ queryKey: ['support', 'look', id], queryFn: () => get<Seen>(`${pathOf(id, true)}/server`), refetchInterval: what === 'server' ? 5000 : false, retry: false, gcTime: 0 });
    return (
        <Card className='supp-look'>
            {!data || error ? (
                <Pending error={error} again={() => void refetch()} />
            ) : (
                <>
                    {data.may.files && (
                        <Tabs
                            label={t('look.which')}
                            value={what}
                            onChange={setWhat}
                            choices={[
                                { value: 'server', label: t('look.server') },
                                { value: 'files', label: t('look.files') },
                            ]}
                        />
                    )}
                    {what === 'server' ? (
                        <>
                            {data.address && (
                                <p className='supp-soft'>
                                    {t('look.address')} <bdi>{data.address}</bdi>
                                </p>
                            )}
                            <FactsView facts={data} live />
                        </>
                    ) : (
                        <Files id={id} />
                    )}
                </>
            )}
        </Card>
    );
}

function Files({ id }: { id: string }) {
    const { t, locale } = useWords();
    // Folders and files are steps of the browser.
    const [path, setPath] = useAddress('folder');
    const [file, setFile] = useStep<string | null>(null, (one) => one ?? '', (name) => name, 'file');
    const folder = useQuery({ queryKey: ['support', 'folder', id, path], queryFn: () => get<Folder>(`${pathOf(id, true)}/folder`, { path }), retry: false, gcTime: 0 });
    const text = useQuery({ queryKey: ['support', 'file', id, file], queryFn: () => get<{ text: string; hidden: number }>(`${pathOf(id, true)}/file`, { path: file }), enabled: file !== null, retry: false, gcTime: 0 });
    const up = path.split('/').slice(0, -1).join('/');
    if (file !== null)
        return (
            <div className='supp-in supp-stack'>
                <div className='supp-actions'>
                    <Button isSecondary size='small' onClick={() => setFile(null)}>
                        {t('back')}
                    </Button>
                    <bdi dir='ltr' className='supp-path'>
                        /{file}
                    </bdi>
                </div>
                {!text.data ? (
                    <Pending error={text.error} again={() => void text.refetch()} />
                ) : (
                    <>
                        {text.data.hidden > 0 && <p className='supp-soft'>{t('facts.hidden', { count: text.data.hidden })}</p>}
                        <pre dir='ltr' tabIndex={0} aria-label={file} className='supp-console supp-tall'>
                            {text.data.text}
                        </pre>
                    </>
                )}
            </div>
        );
    return (
        <div className='supp-stack'>
            <bdi dir='ltr' className='supp-path'>
                /{path}
            </bdi>
            {!folder.data ? (
                <>
                    <Pending error={folder.error} again={() => void folder.refetch()} />
                    {folder.error && path && (
                        <Button isSecondary size='small' onClick={() => setPath(up)}>
                            {t('back')}
                        </Button>
                    )}
                </>
            ) : (
                <ul className='supp-entries'>
                    {path && (
                        <li>
                            <button type='button' onClick={() => setPath(up)}>
                                <ChevronLeft aria-hidden size={18} />
                                {t('look.up')}
                            </button>
                        </li>
                    )}
                    {folder.data.entries.map((one) => (
                        <li key={one.name}>
                            <button type='button' onClick={() => (one.folder ? setPath(path ? `${path}/${one.name}` : one.name) : setFile(path ? `${path}/${one.name}` : one.name))}>
                                {one.folder ? <FolderSign aria-hidden size={18} /> : <File aria-hidden size={18} />}
                                <bdi>{one.name}</bdi>
                                {!one.folder && <span className='supp-soft'>{bytes(one.size, locale)}</span>}
                            </button>
                        </li>
                    ))}
                    {folder.data.entries.length === 0 && <li className='supp-soft'>{t('look.empty')}</li>}
                    {folder.data.more && <li className='supp-soft'>{t('look.more')}</li>}
                </ul>
            )}
        </div>
    );
}
