import { Input, useDebouncedCallback } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { type ReactNode, useId, useState } from 'react';
import { Pending, Row } from '../parts';
import { useWords } from '../words';
import { type Found, people } from './api';

/** Looks for an account by name or address. */
export function Find({ label, children }: { label: string; children: (found: Found) => ReactNode }) {
    const { t } = useWords();
    const field = useId();
    const [typed, setTyped] = useState('');
    const [q, setQ] = useState('');
    const later = useDebouncedCallback((text: string) => setQ(text.trim()), 300);
    const { data, error, refetch } = useQuery({ queryKey: ['support', 'admin-people', q], queryFn: () => people(q), enabled: q !== '', gcTime: 0 });
    return (
        <>
            <Row id={field} label={label}>
                <Input
                    id={field}
                    type='search'
                    value={typed}
                    maxLength={100}
                    autoComplete='off'
                    onChange={(event) => {
                        setTyped(event.currentTarget.value);
                        later(event.currentTarget.value);
                    }}
                />
            </Row>
            {q !== '' &&
                (!data ? (
                    <Pending error={error} again={() => void refetch()} />
                ) : data.length === 0 ? (
                    <p className='supp-soft'>{t('nobody_found')}</p>
                ) : (
                    <ul className='supp-rows'>
                        {data.map((one) => (
                            <li key={one.id}>
                                <div className='supp-row-main'>
                                    <strong>
                                        <bdi>{one.name}</bdi>
                                    </strong>
                                    <span className='supp-soft'>
                                        <bdi>{one.email}</bdi>
                                    </span>
                                </div>
                                {children(one)}
                            </li>
                        ))}
                    </ul>
                ))}
        </>
    );
}
