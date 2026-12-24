import { http, toast } from '@pterodactyl/sdk';
import { useSyncExternalStore } from 'react';
import { base, form, pathOf, put, type State, type Talk } from './api';
import { writeDraft } from './drafts';

/** How long a sent answer can still be taken back. */
export const HOLD = 6000;

export interface Held {
    id: string;
    draft: string;
    text: string;
    files: File[];
    note: boolean;
    then: State;
    once: string;
    until: number;
    sending: boolean;
}

/**
 * Answers of the team wait here for a moment before they go. It does not matter whether the page of the request is still open:
 * going to the next one sends nothing earlier and loses nothing, and closing the panel sends what waits at once.
 */
let held: Held[] = [];
const watchers = new Set<() => void>();
const clocks = new Map<string, number>();
const change = (next: Held[]) => {
    held = next;
    watchers.forEach((tell) => tell());
};

const body = (one: Held) => form({ text: one.text, once: one.once, note: one.note, then: one.then }, one.files);

async function send(id: string, problem: (cause: unknown) => string) {
    const one = held.find((some) => some.id === id);
    if (!one || one.sending) return;
    window.clearTimeout(clocks.get(id));
    change(held.map((some) => (some.id === id ? { ...some, sending: true } : some)));
    try {
        const { data } = await http.post<Talk>(`${base}${pathOf(id, true)}/messages`, body(one), { timeout: 300_000 });
        writeDraft(one.draft, null);
        change(held.filter((some) => some.id !== id));
        put(id, true, data);
    } catch (cause) {
        // Back into the field it came from. The draft still has the text.
        change(held.filter((some) => some.id !== id));
        failed.get(id)?.(one);
        toast.error(problem(cause));
    }
}

/** The field a message came from takes it back when sending fails or when it is undone. */
export const failed = new Map<string, (one: Held) => void>();

export function hold(one: Omit<Held, 'until' | 'sending'>, problem: (cause: unknown) => string) {
    change([...held.filter((some) => some.id !== one.id), { ...one, until: Date.now() + HOLD, sending: false }]);
    clocks.set(
        one.id,
        window.setTimeout(() => void send(one.id, problem), HOLD),
    );
}

export function takeBack(id: string): Held | null {
    const one = held.find((some) => some.id === id);
    if (!one || one.sending) return null;
    window.clearTimeout(clocks.get(id));
    change(held.filter((some) => some.id !== id));
    return one;
}
export const sendNow = send;

export const useHeld = (id: string): Held | null =>
    useSyncExternalStore(
        (tell) => {
            watchers.add(tell);
            return () => watchers.delete(tell);
        },
        () => held.find((one) => one.id === id) ?? null,
    );

window.addEventListener('beforeunload', (event) => {
    // Files are too much for a page that is closing. The browser asks, and meanwhile they go.
    if (held.some((one) => one.files.length > 0)) event.preventDefault();
});
window.addEventListener('pagehide', () => {
    const token = /(?:^|; )XSRF-TOKEN=([^;]*)/.exec(document.cookie)?.[1];
    for (const one of held) {
        if (one.sending || one.files.length > 0) continue;
        // The same "once" as before, so a browser that comes back and sends again makes no second message.
        void fetch(`${base}${pathOf(one.id, true)}/messages`, { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(token ? { 'X-XSRF-TOKEN': decodeURIComponent(token) } : {}) }, body: body(one) }).catch(() => undefined);
    }
});
