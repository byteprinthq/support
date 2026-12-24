import { Button, Card, Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyTitle, PageContentBlock, PageHeading, PanelLink, useCurrentServerUuid, usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { base, type Line, listQuery, startQuery } from './api';
import { Help } from './Help';
import { Away, New } from './New';
import { Pager, Pending, StateOf, Tabs, When } from './parts';
import { Notify } from './team/cards';
import { useWords } from './words';

export const Account = () => <Mine />;
export function OnServer() {
    const uuid = useCurrentServerUuid();
    const { params } = usePanelLocation();
    return uuid ? <Mine server={{ uuid, id: params.id ?? uuid }} /> : null;
}

/** The person's own requests: all of them, or those about one server. */
function Mine({ server }: { server?: { uuid: string; id: string } }) {
    const words = useWords();
    const { t, dir } = words;
    const go = usePanelNavigate();
    const [state, setState] = useState<'going' | 'solved'>('going');
    const [page, setPage] = useState(1);
    const [asking, setAsking] = useState(false);
    const [notify, setNotify] = useState(false);
    const start = useQuery(startQuery);
    const list = useQuery(listQuery({ state, server: server?.uuid, page }));
    const to = (id: string) => ({ extension: 'support', screen: server ? 'server-one' : 'one', params: { request: id, ...(server ? { id: server.id } : {}) } });
    const error = start.error && !start.data ? start.error : list.error && !list.data ? list.error : null;
    const loaded = words.ready && start.data && list.data;
    const possible = start.data?.subjects.some((one) => (server ? one.server !== 'no' : one.server !== 'need' || start.data.servers.length > 0));
    const button = <Button onClick={() => setAsking(true)}>{t('ask')}</Button>;

    return (
        <PageContentBlock title={t('title') || 'Support'} className='supp-page'>
            <div dir={dir}>
                <PageHeading title={t('title')} description={server ? t('about_server') : t('about')} actions={possible && !(list.data?.total === 0 && state === 'going') ? button : undefined} />
                {!loaded ? (
                    <Card>
                        <Pending
                            error={error ?? (words.failed ? new Error() : null)}
                            again={() => {
                                words.again();
                                void start.refetch();
                                void list.refetch();
                            }}
                        />
                    </Card>
                ) : (
                    <div className='supp-stack'>
                        {start.data.welcome && <p className='supp-welcome'>{start.data.welcome}</p>}
                        {!start.data.hours.here && <Away start={start.data} />}
                        <Card>
                            {/* Nothing solved yet: then there is nothing to choose between. */}
                            {(list.data.solved || state === 'solved') && <Tabs
                                label={t('which')}
                                value={state}
                                onChange={(value) => {
                                    setState(value);
                                    setPage(1);
                                }}
                                choices={[
                                    { value: 'going', label: t('going') },
                                    { value: 'solved', label: t('state.solved') },
                                ]}
                            />}
                            {list.data.requests.length === 0 ? (
                                <Empty size='compact' className='supp-none'>
                                    <EmptyHeader>
                                        <EmptyTitle>{t(state === 'solved' ? 'none_solved' : 'none')}</EmptyTitle>
                                        <EmptyDescription>{t(state === 'solved' ? 'none_solved_text' : possible ? 'none_text' : 'none_possible')}</EmptyDescription>
                                    </EmptyHeader>
                                    {state === 'going' && possible && <EmptyContent>{button}</EmptyContent>}
                                </Empty>
                            ) : (
                                <ul className='supp-list'>
                                    {list.data.requests.map((one) => (
                                        <Item key={one.id} line={one} to={to(one.id)} withServer={!server} />
                                    ))}
                                </ul>
                            )}
                            <Pager page={list.data.page} pages={list.data.pages} onPage={setPage} />
                        </Card>
                        {start.data.articles > 0 && <Help />}
                        {!server && (
                            <div className='supp-own'>
                                {(start.data.mail.on || start.data.zrzur) && (
                                    <button type='button' className='supp-quiet-button' onClick={() => setNotify(true)}>
                                        {t('notify.title')}
                                    </button>
                                )}
                                {(list.data.total > 0 || list.data.solved) && (
                                    <a className='supp-quiet-button' href={`${base}/export`} download>
                                        {t('export')}
                                    </a>
                                )}
                            </div>
                        )}
                    </div>
                )}
                {notify && start.data && <Notify mail={start.data.mail} field='mail' zrzur={start.data.zrzur} onClose={() => setNotify(false)} />}
                {asking && start.data && <New start={start.data} server={server?.uuid} onClose={() => setAsking(false)} onDone={(id) => void go(to(id))} />}
            </div>
        </PageContentBlock>
    );
}

function Item({ line, to, withServer }: { line: Line; to: Parameters<typeof PanelLink>[0]['destination']; withServer: boolean }) {
    const { t } = useWords();
    return (
        <li>
            <PanelLink destination={to} className='supp-item' data-unread={line.unread || undefined}>
                <span className='supp-item-main'>
                    <span className='supp-item-title'>
                        <bdi>{line.title}</bdi>
                        {line.unread && <span className='supp-new-mark'>{t('new_answer')}</span>}
                    </span>
                    <span className='supp-item-about'>
                        <span>{line.subject}</span>
                        {withServer && line.server && <bdi>{line.server.name}</bdi>}
                        {line.guest && <span>{t('guest')}</span>}
                    </span>
                </span>
                <span className='supp-item-end'>
                    <StateOf state={line.state} />
                    <When at={line.at} />
                </span>
            </PanelLink>
        </li>
    );
}
