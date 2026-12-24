/**
 * What somebody is writing, kept in this browser until it is sent or thrown away: a closed tab or a crashed browser loses nothing.
 * The name of the person is part of the key, so that somebody else at the same computer does not find it. Files cannot be kept.
 */
const front = 'supp-draft:';
const days = 14;

interface Kept {
    at: number;
    value: unknown;
}

const all = (): string[] => Object.keys(localStorage).filter((key) => key.startsWith(front));

export function readDraft<T>(key: string): T | null {
    try {
        for (const one of all()) {
            const kept = JSON.parse(localStorage.getItem(one) ?? '{}') as Partial<Kept>;
            if (!kept.at || kept.at < Date.now() - days * 86_400_000) localStorage.removeItem(one);
        }
        const kept = localStorage.getItem(front + key);
        return kept === null ? null : ((JSON.parse(kept) as Kept).value as T);
    } catch {
        return null;
    }
}

export function writeDraft(key: string, value: unknown): void {
    try {
        if (value === null || value === '') localStorage.removeItem(front + key);
        else localStorage.setItem(front + key, JSON.stringify({ at: Date.now(), value } satisfies Kept));
    } catch {
        // A browser that keeps nothing only loses the draft.
    }
}
