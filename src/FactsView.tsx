import type { ReactNode } from 'react';
import type { Facts } from './api';
import { bytes, span, useWords } from './words';

/** What a server looked like when somebody asked for help. */
export function FactsView({ facts, live = false }: { facts: Facts; live?: boolean }) {
    const { t, locale } = useWords();
    const { state, limits, software, console: lines, closed } = facts;
    const known = ['running', 'offline', 'starting', 'stopping', 'installing', 'install_failed', 'reinstall_failed', 'suspended', 'restoring_backup'];
    const most = (use: number | undefined, limit: number | undefined) => (limit === undefined ? bytes(use ?? 0, locale) : `${bytes(use ?? 0, locale)} / ${limit === 0 ? '∞' : bytes(limit * 1024 * 1024, locale)}`);
    const limit = (value: number) => (value === 0 ? t('facts.no_limit') : bytes(value * 1024 * 1024, locale));
    const rows: [string, ReactNode][] = [];
    if (state) {
        rows.push([t('facts.state'), known.includes(state.is) ? t(`facts.is.${state.is}`) : state.is]);
        if (state.is === 'running' && state.uptime) rows.push([t('facts.uptime'), span(state.uptime, locale)]);
        if (state.memory !== undefined) {
            rows.push([t('facts.memory'), <bdi key='m'>{most(state.memory, limits?.memory)}</bdi>]);
            rows.push([t('facts.disk'), <bdi key='d'>{most(state.disk, limits?.disk)}</bdi>]);
            rows.push([t('facts.cpu'), <bdi key='c'>{`${(state.cpu ?? 0).toLocaleString(locale)}%${limits?.cpu ? ` / ${limits.cpu}%` : ''}`}</bdi>]);
        }
    } else if (state === null) rows.push([t('facts.state'), t('facts.no_node')]);
    if (limits && state?.memory === undefined) {
        rows.push([t('facts.memory'), limit(limits.memory)], [t('facts.disk'), limit(limits.disk)], [t('facts.cpu'), limits.cpu === 0 ? t('facts.no_limit') : `${limits.cpu}%`]);
    }
    if (limits) rows.push([t('facts.databases'), limits.databases.toLocaleString(locale)], [t('facts.backups'), limits.backups.toLocaleString(locale)]);
    if (software) rows.push([t('facts.egg'), <bdi key='e'>{software.egg}</bdi>], [t('facts.image'), <bdi key='i'>{software.image}</bdi>]);
    return (
        <div className='supp-facts'>
            {rows.length > 0 && (
                <dl>
                    {rows.map(([name, value]) => (
                        <div key={name}>
                            <dt>{name}</dt>
                            <dd>{value}</dd>
                        </div>
                    ))}
                </dl>
            )}
            {closed && <p className='supp-soft'>{t('facts.closed')}</p>}
            {lines && (
                <div>
                    <p className='supp-soft'>
                        {t(live ? 'facts.console_now' : 'facts.console')}
                        {lines.hidden > 0 && ` ${t('facts.hidden', { count: lines.hidden })}`}
                    </p>
                    {lines.lines.length > 0 ? (
                        <pre dir='ltr' tabIndex={0} aria-label={t('facts.console')} className='supp-console'>
                            {lines.lines.join('\n')}
                        </pre>
                    ) : (
                        <p>{t('facts.console_empty')}</p>
                    )}
                </div>
            )}
        </div>
    );
}
