import { queryClient } from '@pterodactyl/sdk';
import { type FetchQueryOptions, keepPreviousData, queryOptions, useQuery, type UseQueryOptions } from '@tanstack/react-query';
import { askAgain, useSaid } from './plans';

export const base = '/api/client/extensions/support';
export type State = 'open' | 'waiting' | 'solved';
export type Rating = 'good' | 'okay' | 'bad';

export interface Question {
    key: string;
    label: string;
    kind: 'line' | 'text' | 'choice';
    options: string[];
    required: boolean;
}
export interface Subject {
    id: number;
    name: string;
    help: string;
    server: 'need' | 'may' | 'no';
    questions: Question[];
    active: boolean;
    preset: boolean;
}
export interface FileRules {
    on: boolean;
    kinds: ('picture' | 'text' | 'archive' | 'pdf')[];
    max_mb: number;
    max_count: number;
    day_mb: number;
}
interface Mail {
    on: boolean;
    wanted: boolean;
}
export interface Rights {
    answer: boolean;
    assign: boolean;
    manage: boolean;
    admin: boolean;
    id: number;
    mail: Mail;
}
export interface Start {
    subjects: Subject[];
    servers: { id: string; name: string; console: boolean }[];
    welcome: string;
    hours: { here: boolean; next: string | null; note: string };
    files: FileRules;
    longest: number;
    access_hours: number;
    silent_days: number;
    mail: Mail;
    team: Rights | null;
    /** How many help articles this person can read. */
    articles: number;
    /** Seconds until the first answer in half of the requests; null: too few to say. */
    usual: number | null;
    /** Whether Zrzur Bot is there. */
    zrzur: boolean;
    person: string;
}
export interface Article {
    id: number;
    title: string;
    text?: string;
    begins?: string;
}
export interface Tag {
    id: number;
    name: string;
}
export interface Line {
    id: string;
    title: string;
    subject: string;
    server: { id: string | null; name: string } | null;
    state: State;
    at: string;
    made: string;
    unread: boolean;
    guest?: boolean;
    person?: string | null;
    assigned?: { id: number; name: string } | null;
    access?: boolean;
    /** 0 low, 1 normal, 2 high, 3 urgent. Only for the team, like everything below. */
    priority?: number;
    tags?: Tag[];
    due?: string | null;
    late?: boolean;
    later?: string | null;
    begins?: string;
}
export interface Sent {
    id: string;
    name: string;
    kind: 'picture' | 'text' | 'archive' | 'pdf';
    size: number;
    width: number | null;
    height: number | null;
}
export interface Facts {
    state?: { is: string; memory?: number; disk?: number; cpu?: number; uptime?: number } | null;
    limits?: { memory: number; disk: number; cpu: number; databases: number; backups: number };
    software?: { egg: string; image: string };
    console?: { lines: string[]; hidden: number } | null;
    /** Something is left out because the reader has no right to it. */
    closed?: boolean;
}
export interface Message {
    id: string;
    kind: 'text' | 'event' | 'facts' | 'gone';
    inner: boolean;
    side: 'person' | 'team' | 'system';
    mine: boolean;
    name: string | null;
    text: string;
    data: (Facts & Record<string, string>) | null;
    at: string;
    files: Sent[];
}
export interface Writer {
    name: string | null;
    team: boolean;
}
export interface Talk extends Line {
    rev: number;
    answers: { label: string; value: string }[];
    messages: Message[];
    more: boolean;
    solved_at: string | null;
    rating: Rating | null;
    rating_text: string | null;
    access_until: string | null;
    writing: Writer[];
    guests: string[];
    person_language?: string;
    /** Nobody has answered yet. */
    first?: boolean;
    may?: { access: boolean; facts: boolean; guests: boolean; rate: boolean; delete: boolean };
}
export interface Page {
    requests: Line[];
    page: number;
    pages: number;
    total: number;
    solved?: boolean;
    counts?: { open: number; waiting: number; later: number; late: number; nobody: number };
}
export interface Filters {
    state: 'going' | State | 'later' | 'all';
    who: string;
    subject: number | null;
    q: string;
    sort: 'new' | 'old' | 'urgent';
    tag?: number;
    priority?: number;
}
export interface Tools {
    people: { id: number; name: string }[];
    replies: { id: number; name: string; text: string }[];
    views: { id: number; name: string; filters: Filters }[];
    subjects: { id: number; name: string }[];
    tags: Tag[];
    /** Whether anybody ever asked. */
    any: boolean;
}
export interface About {
    since: string | null;
    requests: number;
    unsolved: number;
    user_id: number | null;
    server: { name: string; egg: string; state: Facts['state']; limits: { memory: number; disk: number; cpu: number } | null; admin_id: number | null } | null;
    others: { id: number; name: string; suspended: boolean }[];
}
export interface Numbers {
    open: number;
    nobody: number;
    waiting: number;
    new: number;
    solved: number;
    first_answer: number | null;
    new_before: number;
    first_before: number | null;
    hours: number[];
    zone: string;
    helped: number;
    ratings: Record<Rating, number>;
    subjects: { name: string; count: number; first: number | null; bad: number }[];
}
export interface Seen extends Facts {
    name: string;
    address: string | null;
    may: { console: boolean; files: boolean };
}
export interface Folder {
    path: string;
    entries: { name: string; folder: boolean; size: number; at: string | null }[];
    more: boolean;
}

/**
 * A request without the panel's progress line at the top: these pages ask again every few seconds, and nobody wants to see that.
 * What goes wrong looks like an error of the panel's own client.
 */
async function quietly(method: 'GET' | 'POST' | 'DELETE', url: string, body?: unknown, last = false): Promise<unknown> {
    const token = /(?:^|; )XSRF-TOKEN=([^;]*)/.exec(document.cookie)?.[1];
    const answer = await fetch(url, {
        method,
        credentials: 'same-origin',
        // Goes out even when the page is being closed.
        keepalive: last,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(token ? { 'X-XSRF-TOKEN': decodeURIComponent(token) } : {}) },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const data: unknown = await answer.json().catch(() => undefined);
    if (!answer.ok) throw Object.assign(new Error(answer.statusText), { response: { status: answer.status, data } });
    return data;
}

export async function get<T>(path: string, params: Record<string, unknown> = {}): Promise<T> {
    const asked = new URLSearchParams(Object.entries(params).flatMap(([key, value]) => (value === undefined || value === null || value === '' ? [] : [[key, String(value)]])));
    return (await quietly('GET', `${base}${path}${asked.size ? `?${asked}` : ''}`)) as T;
}
export const tell = (path: string, body: unknown = {}): void => void quietly('POST', `${base}${path}`, body).catch(() => undefined);

export const leave = (path: string): void => void quietly('DELETE', `${base}${path}`, {}, true).catch(() => undefined);

export const startQuery = queryOptions({ queryKey: ['support', 'start'], queryFn: () => get<Start>('/'), staleTime: 60_000 });
export const listQuery = (filters: { state?: string; server?: string; page: number }) =>
    queryOptions({ queryKey: ['support', 'mine', filters], queryFn: () => get<Page>('/requests', filters), refetchInterval: 20_000, placeholderData: keepPreviousData });
export const inboxQuery = (filters: Filters, page: number) =>
    queryOptions({ queryKey: ['support', 'inbox', filters, page], queryFn: () => get<Page>('/team/requests', { ...filters, subject: filters.subject ?? undefined, page }), refetchInterval: 15_000, placeholderData: keepPreviousData });
export const toolsQuery = queryOptions({ queryKey: ['support', 'tools'], queryFn: () => get<Tools>('/team/tools'), staleTime: 30_000 });
export const numbersQuery = queryOptions({ queryKey: ['support', 'numbers'], queryFn: () => get<Numbers>('/team/numbers'), staleTime: 30_000 });

export const pathOf = (id: string, team: boolean) => `${team ? '/team' : ''}/requests/${id}`;
export const talkKey = (id: string, team: boolean) => ['support', 'talk', team ? 'team' : 'person', id];
export const talkQuery = (id: string, team: boolean) =>
    queryOptions({ queryKey: talkKey(id, team), queryFn: () => get<Talk | { merged: string }>(pathOf(id, team)), refetchOnWindowFocus: true, retry: (count, cause) => count < 2 && (cause as { response?: { status: number } }).response?.status !== 404 });

/** Puts what a change answered into the page at once. The lists ask again. */
export function put(id: string, team: boolean, talk: Talk) {
    queryClient.setQueryData(talkKey(id, team), talk);
    refreshLists();
}
export function refreshLists() {
    for (const list of ['mine', 'inbox', 'count', 'server', 'numbers']) void queryClient.invalidateQueries({ queryKey: ['support', list] });
    askAgain();
}

/** Asks every few seconds whether there is something new, and only then for the conversation itself. */
export function useNews(id: string, team: boolean, rev: number | undefined): { writing: Writer[]; here: string[] } {
    const { data } = useQuery({
        queryKey: ['support', 'now', team, id],
        queryFn: async () => {
            // The team also says that it has the request open, so that colleagues see it.
            const now = (team ? await quietly('POST', `${base}${pathOf(id, true)}/here`, {}) : await get(`${pathOf(id, false)}/now`)) as { rev: number; writing: Writer[]; here?: string[] };
            const known = queryClient.getQueryData<Talk>(talkKey(id, team));
            if (known && 'rev' in known && known.rev !== now.rev) {
                await queryClient.invalidateQueries({ queryKey: talkKey(id, team) });
                refreshLists();
            }
            return { writing: now.writing, here: now.here ?? [] };
        },
        enabled: rev !== undefined,
        refetchInterval: 4000,
        gcTime: 0,
    });
    return data ?? nobody;
}
const nobody = { writing: [], here: [] };

/** The number at the inbox: open requests nobody has, and one's own. */
export function useOpenCount() {
    const { data } = useQuery({ queryKey: ['support', 'count'], queryFn: () => get<{ open: number }>('/team/count'), staleTime: 30_000, refetchInterval: 60_000 });
    return data?.open || null;
}

/**
 * Whether a page exists for this person. The panel shows "not found" as soon as this says no, so it must not say no before the answer is here:
 * until then React waits. When the question itself fails, the address stays open and the page says what went wrong.
 */
function useKnown<T>(query: Pick<UseQueryOptions<T>, 'queryKey' | 'queryFn' | 'staleTime'>, path: string, fits: (data: T) => boolean, enabled = true): boolean {
    const { data, isPending, errorUpdateCount } = useQuery({ ...query, enabled, retry: 2, retryOnMount: false });
    if (data !== undefined) return fits(data);
    if (!enabled) return false;
    // Waits only for the first answer: after a failure the page is there and asks again itself.
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    if (isPending && errorUpdateCount === 0) throw queryClient.fetchQuery({ ...query, retry: 2 } as FetchQueryOptions<T>).catch(() => undefined);
    return location.pathname.includes(path);
}
export const useIsTeam = (): boolean => useKnown<Start>(startQuery as UseQueryOptions<Start>, '/support-inbox', (start) => (start.team ?? null) !== null);

interface ServerState {
    on: boolean;
    unread: number;
}
const serverQuery = (uuid: string) => ({
    queryKey: ['support', 'server', uuid],
    queryFn: async () => (await quietly('GET', `/api/client/servers/${uuid}/extensions/support`)) as ServerState,
    staleTime: 30_000,
    refetchInterval: 60_000,
});
// Mostly the panel has said it with the server; then nothing is asked here, not every minute either.
export const useServerUnread = (uuid: string | undefined): number | null => {
    const said = useSaid<ServerState>('support', uuid);
    const { data } = useQuery({ ...serverQuery(uuid ?? ''), enabled: uuid !== undefined && !said, retry: false });
    return (said ?? data)?.unread || null;
};
export const useOnServer = (uuid: string | undefined): boolean => {
    const said = useSaid<ServerState>('support', uuid);
    const asked = useKnown<ServerState>(serverQuery(uuid ?? ''), '/support', (state) => state.on, uuid !== undefined && !said);
    return said ? said.on : asked;
};

export const once = (): string => `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;

/** Large photos are made smaller here, so that a phone sends less and the panel has less to do. Everything else goes as it is. */
export async function lighter(file: File): Promise<File> {
    if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return file;
    try {
        const picture = await createImageBitmap(file);
        const part = Math.min(1, 2560 / Math.max(picture.width, picture.height));
        if (part === 1) return file;
        const canvas = document.createElement('canvas');
        [canvas.width, canvas.height] = [Math.round(picture.width * part), Math.round(picture.height * part)];
        canvas.getContext('2d')?.drawImage(picture, 0, 0, canvas.width, canvas.height);
        picture.close();
        const type = file.type === 'image/png' ? 'image/png' : 'image/jpeg';
        const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, type, 0.9));
        return blob ? new File([blob], file.name, { type }) : file;
    } catch {
        return file;
    }
}

export function form(values: Record<string, unknown>, files: File[] = []): FormData {
    const all = new FormData();
    const add = (key: string, value: unknown) => {
        if (value === null || value === undefined) return;
        if (Array.isArray(value)) value.forEach((one, at) => add(`${key}[${at}]`, one));
        else if (typeof value === 'object') Object.entries(value).forEach(([name, one]) => add(`${key}[${name}]`, one));
        else all.append(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value));
    };
    Object.entries(values).forEach(([key, value]) => add(key, value));
    files.forEach((file) => all.append('files[]', file, file.name));
    return all;
}
