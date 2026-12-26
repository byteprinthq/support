import { Button, Card, Checkbox, http, Input, NumberInput, Select, Switch, TextArea, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import type { FileRules } from '../api';
import { Row } from '../parts';
import { useWords } from '../words';
import { base, fields, type Options, type Setup, setupQuery } from './api';
import { sure } from '../step';
import { mark } from '../mark';

type Whole = 'max_open' | 'max_new_day' | 'max_messages_hour' | 'silent_days' | 'remind_days' | 'target_hours' | 'keep_days' | 'access_hours' | 'console_lines';
type Yes = 'mail' | 'mail_team' | 'mail_title' | 'rating' | 'names' | 'own_delete' | 'access';

export function Settings({ setup, dirty, onDirty }: { setup: Setup; dirty: boolean; onDirty: (dirty: boolean) => void }) {
    const { t, locale, problem } = useWords();
    const client = useQueryClient();
    const [now, setNow] = useState<Options>(setup.options);
    const [wrong, setWrong] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    useNavigationBlocker(dirty, { confirm: sure(t('leave')) });
    useEffect(() => {
        if (Object.keys(wrong).length) document.querySelector('.supp-settings .supp-wrong')?.scrollIntoView({ block: 'center' });
    }, [wrong]);
    const set = (more: Partial<Options>) => {
        setNow((old) => ({ ...old, ...more }));
        onDirty(true);
    };
    const setHours = (more: Partial<Options['hours']>) => set({ hours: { ...now.hours, ...more } });
    const setFiles = (more: Partial<FileRules>) => set({ files: { ...now.files, ...more } });
    const save = async () => {
        setBusy(true);
        try {
            const { data } = await http.put<{ options: Options }>(`${base}/options`, now);
            client.setQueryData(setupQuery.queryKey, (old) => old && { ...old, options: data.options });
            setNow(data.options);
            setWrong({});
            onDirty(false);
            toast.success(t('saved'));
            void client.invalidateQueries({ queryKey: ['support', 'start'] });
        } catch (cause) {
            const found = fields(cause, t);
            setWrong(found);
            toast.error(Object.keys(found).length ? t('look_again') : problem(cause));
        } finally {
            setBusy(false);
        }
    };
    const whole = (key: Whole, min: number, max: number) => (
        <Row id={`supp-${key}`} label={t(`set.${key}`)} help={t(`set.${key}_help`)} error={wrong[key]}>
            <NumberInput id={`supp-${key}`} value={now[key]} min={min} max={max} onValueChange={(value) => set({ [key]: value ?? min })} />
        </Row>
    );
    const yes = (key: Yes) => <Switch checked={now[key]} onChange={(on) => set({ [key]: on })} label={t(`set.${key}`)} description={t(`set.${key}_help`)} />;
    // 5 January 2026 is a Monday.
    const day = (at: number) => new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 0, 5 + at)));

    return (
        <form
            className='supp-settings supp-stack'
            noValidate
            onSubmit={(event) => {
                event.preventDefault();
                if (!busy) void save();
            }}
        >
            <Card title={t('set.people')}>
                <div ref={mark} className='supp-new'>
                    <Row id='supp-welcome' label={t('set.welcome')} help={t('set.welcome_help')} optional error={wrong.welcome}>
                        <TextArea id='supp-welcome' rows={2} maxLength={500} value={now.welcome} onChange={(event) => set({ welcome: event.currentTarget.value })} />
                    </Row>
                    {yes('mail')}
                    {yes('mail_team')}
                    {yes('mail_title')}
                    {yes('rating')}
                    {yes('names')}
                    {yes('own_delete')}
                </div>
            </Card>
            <Card title={t('set.hours')}>
                <div ref={mark} className='supp-new'>
                    <Switch checked={now.hours.on} onChange={(on) => setHours({ on })} label={t('set.hours_on')} description={t('set.hours_help')} />
                    {now.hours.on && (
                        <div ref={mark} className='supp-new supp-in'>
                            <Row id='supp-zone' label={t('set.zone')} error={wrong['hours.zone']}>
                                <Select id='supp-zone' value={now.hours.zone} searchPlaceholder={t('search')} emptyMessage={t('nothing')} onChange={(zone) => setHours({ zone: String(zone) })} options={setup.zones.map((one) => ({ value: one, label: one.replaceAll('_', ' ') }))} />
                            </Row>
                            <ul className='supp-days'>
                                {now.hours.days.map((times, at) => {
                                    const change = (value: [string, string] | null) => setHours({ days: now.hours.days.map((one, n) => (n === at ? value : one)) });
                                    const bad = wrong[`hours.days.${at}.0`] ?? wrong[`hours.days.${at}.1`];
                                    return (
                                        <li key={at}>
                                            <label htmlFor={`supp-day-${at}`} className='supp-check'>
                                                <Checkbox id={`supp-day-${at}`} checked={times !== null} onChange={(on) => change(on ? ['09:00', '18:00'] : null)} />
                                                {day(at)}
                                            </label>
                                            {times ? (
                                                <span className='supp-times' dir='ltr'>
                                                    <Input type='time' value={times[0]} aria-label={t('set.from_of', { day: day(at) })} onChange={(event) => change([event.currentTarget.value, times[1]])} />
                                                    <Input type='time' value={times[1]} aria-label={t('set.until_of', { day: day(at) })} onChange={(event) => change([times[0], event.currentTarget.value])} />
                                                </span>
                                            ) : (
                                                <span className='supp-soft'>{t('set.nobody')}</span>
                                            )}
                                            {bad && <p className='supp-help supp-wrong'>{bad}</p>}
                                        </li>
                                    );
                                })}
                            </ul>
                            {wrong['hours.days'] && <p className='supp-help supp-wrong'>{wrong['hours.days']}</p>}
                            <Row id='supp-note' label={t('set.note')} help={t('set.note_help')} optional error={wrong['hours.note']}>
                                <TextArea id='supp-note' rows={2} maxLength={300} value={now.hours.note} onChange={(event) => setHours({ note: event.currentTarget.value })} />
                            </Row>
                        </div>
                    )}
                </div>
            </Card>
            <Card title={t('set.files')}>
                <div ref={mark} className='supp-new'>
                    <Switch checked={now.files.on} onChange={(on) => setFiles({ on })} label={t('set.files_on')} description={t('set.files_help')} />
                    {now.files.on && (
                        <div ref={mark} className='supp-new supp-in'>
                            <div className='supp-parts'>
                                {(['picture', 'text', 'archive', 'pdf'] as const).map((kind) => (
                                    <label key={kind} htmlFor={`supp-kind-${kind}`} className='supp-check'>
                                        <Checkbox id={`supp-kind-${kind}`} checked={now.files.kinds.includes(kind)} onChange={(on) => setFiles({ kinds: on ? [...now.files.kinds, kind] : now.files.kinds.filter((one) => one !== kind) })} />
                                        {t(`set.kind_${kind}`)}
                                    </label>
                                ))}
                            </div>
                            <div className='supp-grid'>
                                <Row id='supp-max_mb' label={t('set.max_mb')} help={setup.upload_mb > 0 && now.files.max_mb * now.files.max_count > setup.upload_mb ? t('set.php_limit', { size: setup.upload_mb }) : undefined} error={wrong['files.max_mb']}>
                                    <NumberInput id='supp-max_mb' value={now.files.max_mb} min={1} max={50} onValueChange={(value) => setFiles({ max_mb: value ?? 1 })} />
                                </Row>
                                <Row id='supp-max_count' label={t('set.max_count')} error={wrong['files.max_count']}>
                                    <NumberInput id='supp-max_count' value={now.files.max_count} min={1} max={10} onValueChange={(value) => setFiles({ max_count: value ?? 1 })} />
                                </Row>
                                <Row id='supp-day_mb' label={t('set.day_mb')} error={wrong['files.day_mb']}>
                                    <NumberInput id='supp-day_mb' value={now.files.day_mb} min={1} max={5000} onValueChange={(value) => setFiles({ day_mb: value ?? 1 })} />
                                </Row>
                            </div>
                        </div>
                    )}
                </div>
            </Card>
            <Card title={t('set.server')}>
                <div ref={mark} className='supp-new'>
                    {yes('access')}
                    <div className='supp-grid'>
                        {now.access && whole('access_hours', 1, 720)}
                        {whole('console_lines', 5, 100)}
                    </div>
                    <Row id='supp-eggs' label={t('set.without_eggs')} help={t('set.without_eggs_help')} optional error={Object.entries(wrong).find(([key]) => key.startsWith('without_eggs'))?.[1]}>
                        <Select id='supp-eggs' multiple value={now.without_eggs} placeholder={t('none_chosen')} searchPlaceholder={t('search')} emptyMessage={t('nothing')} onChange={(eggs) => set({ without_eggs: eggs.map(Number) })} options={setup.eggs.map((one) => ({ value: one.id, label: one.name }))} />
                    </Row>
                </div>
            </Card>
            <Card title={t('set.limits')}>
                <div className='supp-grid'>
                    {whole('max_open', 1, 100)}
                    {whole('max_new_day', 1, 200)}
                    {whole('max_messages_hour', 3, 500)}
                </div>
            </Card>
            <Card title={t('set.time')}>
                <div className='supp-grid'>
                    {whole('target_hours', 0, 720)}
                    {whole('silent_days', 0, 365)}
                    {now.silent_days > 0 && whole('remind_days', 0, 30)}
                    {whole('keep_days', 0, 3650)}
                </div>
            </Card>
            <div className='supp-save' data-changed={dirty || undefined}>
                <Button type='submit' isLoading={busy} disabled={!dirty}>
                    {t('save')}
                </Button>
            </div>
        </form>
    );
}
