import { http, useCurrentServerRequired, usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback } from 'react';

export type Kind = 'plugin' | 'mod' | 'modpack' | 'datapack' | 'resourcepack';
export type Fits = 'yes' | 'version' | 'software' | 'unknown';
/** A text, or a part with its children. Built by php/Page.php from what an author wrote. */
export type Rich = string | { t: string; a?: { href?: string; src?: string; alt?: string; start?: number }; c?: Rich[] };

export interface Setup {
    software: string | null;
    label: string;
    game: string | null;
    kind: string;
    chosen: boolean;
    why: string[];
    types: Kind[];
    folder: string | null;
}
export interface Start {
    setup: Setup;
    sources: { id: string; name: string; types: Kind[] }[];
    can: { install: boolean; manage: boolean; packs: boolean; backup: boolean };
    change: string | null;
    software: Record<string, string>;
    /** The largest file Plans allows, in MB; 0 is no limit of the plan. */
    up_to: number;
    /** Kinds and sources that fit this server but its plan leaves out. */
    barred: { kinds: Kind[]; sources: string[] };
}
export interface Hit {
    source: string;
    id: string;
    type: Kind;
    title: string;
    text: string;
    icon: string | null;
    author: string;
    downloads: number;
    updated: string;
    tags: string[];
    link: string | null;
    away: boolean;
    here: string | null;
    range: string;
    fits: Fits;
}
export interface Project extends Omit<Hit, 'fits'> {
    body: Rich[];
    licence: { name: string; link: string | null };
    links: Record<string, string>;
    gallery: { src: string; title: string }[];
}
export interface Version {
    id: string;
    number: string;
    name: string;
    date: string;
    channel: 'release' | 'beta' | 'alpha';
    loaders: string[];
    range: string;
    downloads: number;
    size: number | null;
    file: string | null;
    away: string | null;
    fits: Fits;
}
export interface Need {
    source: string;
    id: string | null;
    name: string;
    kind: 'required' | 'optional' | 'clash';
    link: string | null;
}
export interface Wanted {
    source: string;
    project: string;
    version?: string | null;
    type: Kind;
}
export interface Plan {
    items: (Wanted & {
        title: string;
        icon: string | null;
        for: string | null;
        number: string;
        does: 'install' | 'update' | 'same';
        was: string | null;
        older: boolean;
        there: string | null;
        checked: boolean;
        path: string;
        size: number;
    })[];
    offers: (Wanted & { title: string; text: string; icon: string | null; for: string })[];
    remarks: { code: string; values: Record<string, string>; link: string | null }[];
    size: number;
    key: string;
}
export interface HereFile {
    path: string;
    name: string;
    type: Kind;
    size: number | null;
    modified: string;
    folder: boolean;
    off: boolean;
    read: boolean;
    about: { name: string; version: string; text: string } | null;
    origin: { source: string; project: string; number: string; title: string; icon: string | null; link: string | null } | null;
}
export interface Installed {
    files: HereFile[];
    unread: number;
    /** Is there something to read or forget, and may this person set it off? */
    tidy: boolean;
    resourcepack: { title: string; url: string } | null;
    restart: boolean;
}
export interface Review {
    game: string | null;
    loader: string | null;
    loader_version: string;
    number: string;
    fits: boolean;
    files: number;
    extras: number;
    size: number;
    skipped: number;
    replaced: number;
    replaces: string[];
    left: string[];
    others: number;
    before: string | null;
    outdated: number;
}
export interface Change {
    id: string;
    kind: 'install' | 'update' | 'remove' | 'switch' | 'pack';
    status: 'reading' | 'review' | 'waiting' | 'running' | 'done' | 'failed' | 'undoing' | 'undone';
    about: { title: string; names: string[]; icon?: string | null; on?: boolean; older?: boolean; review?: Review };
    trouble: { why: string; values: Record<string, string | number> } | null;
    done: number;
    total: number;
    undo: boolean;
    /** Why something that is finished cannot be taken back. */
    stuck: { why: 'old' | 'later'; name: string } | null;
    person: string | null;
    at: string;
    ended: string | null;
    may: boolean;
}

/** Which sentence of doing.* and did.* belongs to a change. */
export const deed = (change: Change) => (change.kind === 'update' && change.about.older ? 'older' : change.kind);

export const isBusy = (change: Change) => ['reading', 'waiting', 'running', 'undoing'].includes(change.status);

/** Asks our own routes of the server that is open. */
export function useApi() {
    const { uuid } = useCurrentServerRequired().attributes;
    const base = `/api/client/servers/${uuid}/extensions/market`;

    return {
        uuid,
        get: async <T>(path: string, params?: Record<string, unknown>) => (await http.get<T>(base + path, { params, timeout: 60000 })).data,
        send: async <T>(method: 'post' | 'put' | 'delete', path: string, data?: unknown) => (await http.request<T>({ method, url: base + path, data, timeout: 60000 })).data,
    };
}

export function useAsk<T>(path: string, params?: Record<string, unknown>, options: { enabled?: boolean; stale?: number; keep?: boolean; every?: (data: T | undefined) => number | false } = {}) {
    const api = useApi();

    return useQuery<T>({
        queryKey: ['market', api.uuid, path, params ?? null],
        queryFn: () => api.get<T>(path, params),
        enabled: options.enabled ?? true,
        staleTime: options.stale ?? 60_000,
        placeholderData: options.keep ? keepPreviousData : undefined,
        refetchInterval: options.every ? (query) => options.every!(query.state.data) : false,
        retry: false,
    });
}

/** After something has changed on the server: what the pages show about it is read again. */
export function useRefresh() {
    const { uuid } = useApi();
    const client = useQueryClient();

    return useCallback(() => {
        for (const path of ['/installed', '/updates', '/changes', '/search', '/project', '/versions']) void client.invalidateQueries({ queryKey: ['market', uuid, path] });
    }, [client, uuid]);
}

/** Starts a change and shows it at the top of the page. */
export function useStartChange<TInput>(method: 'post' | 'put', path: (input: TInput) => string, done?: () => void) {
    const api = useApi();
    const client = useQueryClient();

    return useMutation({
        mutationFn: (input: TInput) => api.send<Change>(method, path(input), input),
        onSuccess: (change) => {
            client.setQueryData(['market', api.uuid, `/changes/${change.id}`, null], change);
            client.setQueryData(['market', api.uuid, 'current'], change.id);
            done?.();
        },
    });
}

export interface Place {
    tab?: 'installed' | 'changes';
    source?: string;
    type?: Kind;
    q?: string;
    sort?: string;
    tag?: string;
    all?: boolean;
    page?: number;
    project?: string;
}

/** Where we are stands in the address, so back, reload and a sent link all work. */
export function usePlace(): [Place, (next: Place, replace?: boolean) => void] {
    const { search: raw, params } = usePanelLocation();
    const search = (raw ?? {}) as Record<string, unknown>;
    const navigate = usePanelNavigate();
    const text = (name: string) => (search[name] === undefined || search[name] === null ? undefined : String(search[name]));
    const place: Place = {
        tab: text('tab') as Place['tab'],
        source: text('source'),
        type: text('type') as Kind | undefined,
        q: text('q'),
        sort: text('sort'),
        tag: text('tag'),
        all: text('all') === 'true' || undefined,
        page: Number(text('page')) || undefined,
        project: text('project'),
    };
    const go = (next: Place, replace = false) => void navigate({ extension: 'market', screen: 'main', params: { id: params.id ?? '' }, search: Object.fromEntries(Object.entries(next).filter(([, value]) => value !== undefined && value !== '' && value !== false)), replace });

    return [place, go];
}
