import { Checkbox, http, Spinner } from '@pterodactyl/sdk';
import { useEffect, useId, useState } from 'react';
import { base, type Facts } from './api';
import { FactsView } from './FactsView';
import { useWords } from './words';

type Part = 'state' | 'limits' | 'software' | 'console';
const parts: Part[] = ['state', 'limits', 'software', 'console'];
export interface Agreed {
    facts_key: string;
    facts: Part[];
}

/** What can be added about a server. The person sees exactly what will be sent, and what they take out does not go along. */
export function AddFacts({ server, onChange }: { server: string; onChange: (agreed: Agreed | null) => void }) {
    const { t, problem } = useWords();
    const field = useId();
    const [found, setFound] = useState<{ key: string; facts: Facts } | null>(null);
    const [wrong, setWrong] = useState('');
    const [chosen, setChosen] = useState<Part[]>(parts);
    useEffect(() => {
        let gone = false;
        setFound(null);
        setWrong('');
        http.post<{ key: string; facts: Facts }>(`${base}/facts`, { server })
            .then(({ data }) => !gone && setFound(data))
            .catch((cause: unknown) => !gone && setWrong(problem(cause)));
        return () => {
            gone = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [server]);
    const there = found ? parts.filter((part) => found.facts[part] !== null) : [];
    const going = there.filter((part) => chosen.includes(part));
    const agreed = found && going.length ? `${found.key} ${going.join(' ')}` : '';
    useEffect(() => {
        const [facts_key, ...facts] = agreed.split(' ');
        onChange(facts_key ? { facts_key, facts: facts as Part[] } : null);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [agreed]);

    if (wrong)
        return (
            <p role='alert' className='supp-help supp-wrong'>
                {wrong}
            </p>
        );
    if (!found) return <Spinner size='small' />;
    return (
        <div className='supp-add-facts'>
            <fieldset>
                <legend className='supp-help'>{t('facts.choose')}</legend>
                <div className='supp-parts'>
                    {there.map((part) => (
                        <label key={part} htmlFor={`${field}-${part}`} className='supp-check'>
                            <Checkbox id={`${field}-${part}`} checked={chosen.includes(part)} onChange={(on) => setChosen((now) => (on ? [...now, part] : now.filter((one) => one !== part)))} />
                            {t(`facts.part.${part}`)}
                        </label>
                    ))}
                </div>
            </fieldset>
            {going.length > 0 && (
                <div className='supp-preview'>
                    <FactsView facts={Object.fromEntries(going.map((part) => [part, found.facts[part]]))} />
                </div>
            )}
        </div>
    );
}
