import { http, httpErrorToHuman, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

export type Say = (key: string, values?: Record<string, string | number>) => string;

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * They come from our own route in one piece. For any language but English the panel asks its route for two at once ("ar+en"), and that
 * route refuses; people would read the names of the words then.
 */
export function useWords() {
    const { locale } = useExtensionTranslation('ui');
    const { data, error, refetch } = useQuery({
        queryKey: ['support', 'words', locale],
        queryFn: async () => (await http.get<{ words: Record<string, string> }>(`/api/client/extensions/support/words/${encodeURIComponent(locale)}`)).data.words,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const t: Say = (key, values = {}) => {
        if (!data) return '';
        const form = typeof values.count === 'number' ? `${key}_${new Intl.PluralRules(locale).select(values.count)}` : key;
        const text = data[form] ?? data[key] ?? key;
        return text.replace(/:([a-z_]+)/g, (all, name: string) => (name in values ? (typeof values[name] === 'number' ? values[name].toLocaleString(locale) : values[name]) : all));
    };

    return {
        t,
        locale,
        ready: data !== undefined,
        failed: error !== null && data === undefined,
        again: () => void refetch(),
        /** The panel itself does not turn its pages round. */
        dir: locale.startsWith('ar') ? ('rtl' as const) : ('ltr' as const),
        /** What went wrong, in the language of the reader. */
        problem: (cause: unknown): string => {
            const refused = refusal(cause);
            return refused && data?.[`why.${refused.reason}`] ? t(`why.${refused.reason}`, refused.names) : httpErrorToHuman(cause);
        },
    };
}

export interface Refusal {
    reason: string;
    names: Record<string, string | number>;
    field: string | null;
}

export function refusal(cause: unknown): Refusal | null {
    const data = (cause as { response?: { data?: Partial<Refusal> } } | null)?.response?.data;
    return typeof data?.reason === 'string' ? { reason: data.reason, names: data.names ?? {}, field: data.field ?? null } : null;
}

export const status = (cause: unknown): number | undefined => (cause as { response?: { status?: number } } | null)?.response?.status;

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
];

/** "3 hours ago" for the last week, a date for everything before. */
export function when(at: string, locale: string, now = Date.now()): string {
    const seconds = (new Date(at).getTime() - now) / 1000;
    if (Math.abs(seconds) > 7 * 86_400) return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(at));
    const [unit, size] = steps.find(([, size]) => Math.abs(seconds) >= size) ?? ['second', 0];
    return new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(size ? Math.trunc(seconds / size) : 0, unit);
}

export const exactly = (at: string, locale: string): string => new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(at));

/** "45 minutes", "3 hours", "2 days": the largest unit that fits. */
export function span(seconds: number, locale: string): string {
    const [unit, size] = seconds >= 172_800 ? ['day', 86_400] : seconds >= 5400 ? ['hour', 3600] : ['minute', 60];
    return new Intl.NumberFormat(locale, { style: 'unit', unit: unit as string, unitDisplay: 'long', maximumFractionDigits: 0 }).format(Math.max(1, Math.round(seconds / (size as number))));
}

export function bytes(count: number, locale: string): string {
    const [unit, size] = count >= 1024 ** 3 ? ['GB', 1024 ** 3] : count >= 1024 ** 2 ? ['MB', 1024 ** 2] : ['KB', 1024];
    return `${(count / (size as number)).toLocaleString(locale, { maximumFractionDigits: count >= (size as number) * 10 ? 0 : 1 })} ${unit}`;
}
