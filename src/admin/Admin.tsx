import { Card, PageContentBlock, PageHeading, usePanelNavigate, Button } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { Pending, Tabs } from '../parts';
import { useWords } from '../words';
import { setupQuery } from './api';
import { Articles } from './Articles';
import { Members } from './Members';
import { Privacy } from './Privacy';
import { Settings } from './Settings';
import { Start } from './Start';
import { Subjects } from './Subjects';

type Part = 'subjects' | 'articles' | 'members' | 'settings' | 'privacy';

export default function Admin() {
    const words = useWords();
    const { t, dir } = words;
    const go = usePanelNavigate();
    const { data, error, refetch } = useQuery(setupQuery);
    const [part, setPart] = useState<Part>('subjects');
    const [dirty, setDirty] = useState(false);
    const change = (to: Part) => {
        if (dirty && part === 'settings' && !window.confirm(t('leave'))) return;
        setDirty(false);
        setPart(to);
    };
    return (
        <PageContentBlock title={t('title') || 'Support'} className='supp-page'>
            <div dir={dir}>
                <PageHeading title={t('title')} description={t('admin.about')} actions={words.ready ? <Button onClick={() => void go({ extension: 'support', screen: 'inbox' })}>{t('admin.inbox')}</Button> : undefined} />
                {!words.ready || !data ? (
                    <Card>
                        <Pending
                            error={error ?? (words.failed ? new Error() : null)}
                            again={() => {
                                words.again();
                                void refetch();
                            }}
                        />
                    </Card>
                ) : (
                    <div className='supp-stack'>
                        <Tabs label={t('admin.parts')} value={part} onChange={change} choices={(['subjects', 'articles', 'members', 'settings', 'privacy'] as const).map((one) => ({ value: one, label: t(`admin.${one}`) }))} />
                        {(part === 'subjects' || part === 'articles') && <Start setup={data} />}
                        {part === 'subjects' && <Subjects setup={data} />}
                        {part === 'articles' && <Articles setup={data} />}
                        {part === 'members' && <Members members={data.members} />}
                        {part === 'settings' && <Settings setup={data} dirty={dirty} onDirty={setDirty} />}
                        {part === 'privacy' && <Privacy />}
                    </div>
                )}
            </div>
        </PageContentBlock>
    );
}
