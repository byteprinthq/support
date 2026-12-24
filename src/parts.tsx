import { Button, Label, Spinner } from '@pterodactyl/sdk';
import type { ReactNode } from 'react';
import type { State } from './api';
import { exactly, useWords, when } from './words';

/** A moment in the language of the reader. The full time stands in the title. */
export function When({ at }: { at: string }) {
    const { locale } = useWords();
    return (
        <time dateTime={at} title={exactly(at, locale)} className='supp-when'>
            <bdi>{when(at, locale)}</bdi>
        </time>
    );
}

export type Tone = 'accent' | 'wait' | 'good' | 'bad' | 'quiet';

export const Dot = ({ tone }: { tone: Tone }) => <span aria-hidden className={`supp-dot supp-dot-${tone}`} />;

/** A state in words. The same state asks something else of the person than of the team. */
export function StateOf({ state, team = false }: { state: State; team?: boolean }) {
    const { t } = useWords();
    const mine = team ? state === 'open' : state === 'waiting';
    return (
        <span className='supp-state' data-state={state}>
            <Dot tone={state === 'solved' ? 'good' : mine ? 'accent' : 'quiet'} />
            {t(`state.${team ? 'team_' : ''}${state}`)}
        </span>
    );
}

/** Loading, or what went wrong with a way to try again. */
export function Pending({ error, again }: { error: unknown; again: () => void }) {
    const { t, problem } = useWords();
    return error ? (
        <div role='alert' className='supp-problem'>
            <p>{problem(error)}</p>
            <Button isSecondary onClick={again}>
                {t('again')}
            </Button>
        </div>
    ) : (
        <div className='supp-loading'>
            <Spinner centered />
        </div>
    );
}

/** A question with its field, its help and what is wrong with it. */
export function Row({ id, label, help, error, optional, children }: { id?: string; label: string; help?: ReactNode; error?: string; optional?: boolean; children: ReactNode }) {
    const { t } = useWords();
    return (
        <div className='supp-field' data-wrong={error ? '' : undefined}>
            <Label as={id ? 'label' : 'span'} {...(id ? { htmlFor: id } : {})}>
                {label}
                {optional && <span className='supp-optional'> ({t('optional')})</span>}
            </Label>
            {children}
            {(error || help) && (
                <p id={id && `${id}-help`} className={error ? 'supp-help supp-wrong' : 'supp-help'} role={error ? 'alert' : undefined}>
                    {error || help}
                </p>
            )}
        </div>
    );
}

export interface Choice<T extends string> {
    value: T;
    label: string;
    count?: number;
}

/** One of a few, side by side: the chosen one carries the accent line. */
export function Tabs<T extends string>({ label, value, choices, onChange, small = false }: { label: string; value: T; choices: Choice<T>[]; onChange: (value: T) => void; small?: boolean }) {
    const { locale } = useWords();
    return (
        <div role='group' aria-label={label} className='supp-tabs' data-small={small || undefined}>
            {choices.map((one) => (
                <button key={one.value} type='button' aria-pressed={one.value === value} data-label={one.label} className='supp-tab' onClick={() => onChange(one.value)}>
                    {one.label}
                    {!!one.count && <span className='supp-count'>{one.count.toLocaleString(locale)}</span>}
                </button>
            ))}
        </div>
    );
}

export function Pager({ page, pages, onPage }: { page: number; pages: number; onPage: (page: number) => void }) {
    const { t } = useWords();
    return pages > 1 ? (
        <nav className='supp-pager' aria-label={t('pages')}>
            <Button isSecondary size='small' disabled={page <= 1} onClick={() => onPage(page - 1)}>
                {t('previous')}
            </Button>
            <span>{t('page_of', { page, pages })}</span>
            <Button isSecondary size='small' disabled={page >= pages} onClick={() => onPage(page + 1)}>
                {t('next')}
            </Button>
        </nav>
    ) : null;
}
