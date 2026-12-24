import { http } from '@pterodactyl/sdk';
import { queryOptions } from '@tanstack/react-query';
import type { FileRules, Subject } from '../api';
import type { Say } from '../words';

export const base = '/api/admin/extensions/support';

export interface Options {
    welcome: string;
    hours: { on: boolean; zone: string; days: ([string, string] | null)[]; note: string };
    max_open: number;
    max_new_day: number;
    max_messages_hour: number;
    files: FileRules;
    silent_days: number;
    keep_days: number;
    mail: boolean;
    mail_team: boolean;
    mail_title: boolean;
    rating: boolean;
    names: boolean;
    own_delete: boolean;
    access: boolean;
    access_hours: number;
    console_lines: number;
    without_eggs: number[];
    target_hours: number;
    remind_days: number;
}
export interface OwnSubject extends Subject {
    team: number[];
    turn: boolean;
    target_hours: number | null;
    priority: number;
    first: string;
}
export interface OwnArticle {
    id: number;
    title: string;
    text: string;
    words: string;
    language: string;
    subject_id: number | null;
    active: boolean;
    helped: number;
}
export type SetName = 'hosting' | 'friends';
export type Begin = Record<SetName, { subjects: string[]; replies: string[]; articles: string[] }>;
export interface Member {
    id: number;
    name: string;
    answer: boolean;
    assign: boolean;
    manage: boolean;
}
export interface Setup {
    options: Options;
    subjects: OwnSubject[];
    articles: OwnArticle[];
    team: { id: number; name: string }[];
    replies: number;
    begin: Begin;
    zrzur: boolean;
    members: Member[];
    eggs: { id: number; name: string }[];
    zones: string[];
    upload_mb: number;
}
export interface Found {
    id: number;
    name: string;
    email: string;
    admin: boolean;
    requests: number;
}

export const setupQuery = queryOptions({ queryKey: ['support', 'admin'], queryFn: async () => (await http.get<Setup>(base)).data, refetchOnWindowFocus: false });
export const people = async (q: string) => (await http.get<{ people: Found[] }>(`${base}/people`, { params: { q } })).data.people;

/** What is wrong, by field. The panel's own sentences are English and name a field like a program does, so ours take their place. */
export function fields(cause: unknown, t: Say): Record<string, string> {
    const errors = (cause as { response?: { data?: { errors?: { meta?: { source_field?: string; rule?: string } }[] } } } | null)?.response?.data?.errors ?? [];
    const found: Record<string, string> = {};
    for (const { meta } of errors) if (meta?.source_field) found[meta.source_field] ??= t(meta.source_field === 'hours.days' ? 'why.no_hours' : meta.source_field.startsWith('hours.days') ? 'why.hours_order' : meta.rule?.startsWith('required') ? 'needed' : 'unfit');
    return found;
}
