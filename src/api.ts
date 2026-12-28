import { http, useCurrentServerRequired, usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { keepPreviousData, queryOptions, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { useCallback, useEffect } from 'react';

export type Kind = 'plugin' | 'mod' | 'modpack' | 'datapack' | 'resourcepack';
/** Which half of the game a Bedrock pack changes. */
export type Side = 'behavior' | 'resource';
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
    /** Everything there is for the game. */
    types: Kind[];
    /** What this software can load as it is. */
    loads: Kind[];
    folder: string | null;
    world: string;
}
export interface Start {
    setup: Setup;
    sources: { id: string; name: string; types: Kind[]; sorts: string[] }[];
    can: { install: boolean; manage: boolean; packs: boolean; backup: boolean; restart: boolean };
    /** Is there a tab for crossplay? */
    crossplay: boolean;
    change: string | null;
    software: Record<string, string>;
    /** The largest file Plans allows, in MB; 0 is no limit of the plan. */
    up_to: number;
    /** Kinds and sources that fit this server but its plan leaves out. */
    barred: { kinds: Kind[]; sources: string[] };
    /** Sources that know the game but have no list for this server. */
    left: { name: string; why: 'software' | 'key' }[];
    /** Changes when the server has become something else. */
    seen: string;
    /** The list for what stands in the address, as far as the panel knew it without asking anybody. */
    first: { ask: Record<string, string | number>; filters: Filters | null; found: Found | null } | null;
}
export interface Filters {
    sorts: string[];
    tags: string[];
}
export interface Found {
    hits: Hit[];
    total: number;
    pages: number;
}
export interface Updates {
    updates: Record<string, { id: string; number: string }>;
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
    loaders?: string[];
    /** Only of use on the player's computer. */
    players?: boolean;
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
    /** The same version once more, over what is there. */
    again?: boolean;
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
    /** Mods only players need. They are left out unless they are kept. */
    only: { key: string; title: string }[];
    size: number;
    key: string;
    /** Other software comes first. */
    move: Move | null;
}
export interface HereFile {
    path: string;
    name: string;
    type: Kind;
    size: number | null;
    modified: string;
    folder: boolean;
    off: boolean;
    /** The folder with its settings, when there is one. */
    settings: string | null;
    read: boolean;
    about: { name: string; version: string; text: string } | null;
    origin: { source: string; project: string; version: string; number: string; title: string; icon: string | null; link: string | null } | null;
}
export interface Installed {
    /** Newer versions by path, when they were known without asking. */
    updates: Updates['updates'] | null;
    /** What the server is, to compare with Start.seen. */
    setup: string;
    files: HereFile[];
    unread: number;
    /** Is there something to read or forget, and may this person set it off? */
    tidy: boolean;
    resourcepack: { title: string; url: string } | null;
    restart: boolean;
    pack: OnServer | null;
}
export interface Review {
    game: string | null;
    loader: string | null;
    loader_version: string;
    number: string;
    files: number;
    mods: number;
    extras: number;
    size: number;
    skipped: number;
    skipped_names: string[];
    /** Mods only players need, left out unless they are kept. */
    only?: { sum: string; name: string }[];
    contents: { title: string; link: string | null }[];
    byhand: { name: string; link: string }[];
    replaced: number;
    replaces: string[];
    left: string[];
    /** The version of this pack that is there now, when this is an update. */
    from: string | null;
    /** Changed by the person and by the pack. */
    mine: string[];
    /** Taken off by the person; stays off. */
    missed: string[];
    same: number;
    others: number;
    other_names: string[];
    before: string | null;
    outdated: number;
    /** An archive with packs for Bedrock instead. */
    packs?: AddonFound[];
}
/** What a pack asks of the server itself (php/Move.php). */
export interface Move {
    no_backup: NoBackup;
    change: boolean;
    from: string;
    to: { name: string; version: string; build: string | null } | null;
    java: { needs?: string | number | null } | null;
    egg: string | null;
    how: 'versions_none' | 'versions_old' | 'egg_none' | 'egg_closed' | null;
    world: 'along' | 'fresh' | 'as_is' | null;
    older: boolean;
    held: string | null;
    apart: string[];
    folders: string[];
    running: boolean;
    eula: boolean;
    memory: { has: number; wants: number; tight: boolean };
    space: { need: number; free: number | null };
    stops: { code: string; text: string }[];
    rights: string[];
}
/** What taking the pack off would mean (php/Out.php). */
/** Why no backup can be made now. */
export type NoBackup = 'off' | 'full' | 'soon' | null;
export interface Out {
    title: string;
    number: string;
    files: number;
    mine: string[];
    running: boolean;
    no_backup: NoBackup;
    software: { name: string; how: string | null; stops: { code: string; text: string }[]; rights: { text: string }[]; world: string | null } | null;
    rights: string[];
}
export interface OnServer {
    title: string;
    number: string;
    source: string;
    project: string;
    icon: string | null;
    files: number;
    since: string | null;
    before: string | null;
}
/** php/CrossplayController.php */
export interface CrossplayPort {
    id: number;
    port: number;
    host: string;
    notes: string;
    /** The settings Geyser had before name this one. */
    before: boolean;
}
type Values = Record<string, string | number>;
export interface CrossplayState {
    stop: { why: string; values: Values } | null;
    trouble: { why: string; values: Values } | null;
    on: {
        port: number | null;
        host: string | null;
        files: { role: string; name: string; here: boolean; version: string | null; build: number | null; newer: string | null }[];
        check: { ok: boolean; at: string; version?: string } | null;
    } | null;
    closed: boolean;
    files: { role: string; title: string; number: string; old: string[] }[];
    remarks: string[];
    ports: CrossplayPort[];
    /** Why there is no new port; null: there is one. */
    new: 'right' | 'off' | 'limit' | null;
    running: boolean;
    can: { change: boolean; start: boolean; stop: boolean; check: boolean };
}
/** php/Addons.php */
export interface Addon {
    path: string;
    folder: string;
    type: Side;
    world: string | null;
    id: string | null;
    name: string;
    text: string;
    version: string;
    min: string;
    script: boolean;
    beta: boolean;
    needs: { id: string; version: string }[];
    broken: boolean;
    twice: boolean;
}
export interface AddonState {
    worlds: string[];
    world: string | null;
    played: string | null;
    packs: Addon[];
    more: boolean;
    on: Record<Side, string[]>;
    lost: { id: string; type: Side }[];
    required: boolean;
    beta: boolean;
    running: boolean;
    most: number;
    closed: boolean;
    can: { install: boolean; manage: boolean; start: boolean; stop: boolean };
}
export interface AddonFound {
    key: string;
    id: string;
    type: Side | 'template' | 'skin' | 'other';
    name: string;
    version: string;
    min: string;
    beta: boolean;
    bytes: number;
    here: string | null;
    older: boolean;
    fits: boolean;
    newer: boolean;
    needs: { id: string }[];
}
export interface Change {
    id: string;
    kind: 'install' | 'update' | 'remove' | 'switch' | 'pack' | 'unpack' | 'crossplay' | 'uncross' | 'addons' | 'addon_set' | 'addon_remove' | 'stack';
    status: 'reading' | 'review' | 'waiting' | 'running' | 'done' | 'failed' | 'undoing' | 'undone';
    about: { title: string; names: string[]; icon?: string | null; on?: boolean; older?: boolean; review?: Review; source?: string; project?: string; version?: string; note?: 'eula' | 'slow' | 'silent' | 'port'; renew?: boolean; /** It took itself back. */ fell?: boolean; /** Stopped by a person. */ stopped?: boolean; /** Why it did not take itself back. */ stays?: 'person' | 'settings' | 'files' | 'up' | null; /** What the console said. */ said?: string[] };
    cancel: boolean;
    /** Does the server stop for it, and for the way back? */
    whole: boolean;
    /** What a pack is at right now. */
    step: string | null;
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
export const deed = (change: Change) => (change.kind === 'update' && change.about.older ? 'older' : change.kind === 'crossplay' && change.about.renew ? 'crossplay_new' : change.kind);

export const isBusy = (change: Change) => ['reading', 'waiting', 'running', 'undoing'].includes(change.status);

const address = (server: string) => `/api/client/servers/${server}/extensions/market`;

/** What was read stays for half an hour: who comes back sees it at once, and it is renewed behind that. */
const KEPT = 1_800_000;

const firstOf = ({ tab, project, all, ...place }: Place) => ({ ...place, tab, project, all: all ? 1 : undefined });

/** A page opened by its address: asked while the panel itself still starts. Used once. */
let early: { server: string; answer: Promise<Start> } | null = null;
export function askEarly(server: string, place: Place) {
    const answer = http.get<Start>(`${address(server)}/`, { params: firstOf(place), timeout: 60000 }).then(({ data }) => data);
    answer.catch(() => undefined);
    early = { server, answer };
}

/** The page itself. Its answer brings the first list along, which then stands where the list looks for it. */
export const startOptions = (client: QueryClient, uuid: string, place: Place) =>
    queryOptions({
        queryKey: ['market', uuid, '/', null],
        queryFn: async () => {
            const waiting = early && uuid.startsWith(early.server) ? early.answer : null;
            early = null;
            const start = await (waiting ?? http.get<Start>(`${address(uuid)}/`, { params: firstOf(place), timeout: 60000 }).then(({ data }) => data));
            const { ask, filters, found } = start.first ?? {};
            if (ask && filters) client.setQueryData(['market', uuid, '/filters', { source: ask.source, type: ask.type }], filters);
            if (ask && found) client.setQueryData(['market', uuid, '/search', ask], found);
            return start;
        },
        staleTime: 30_000,
        gcTime: KEPT,
        retry: false,
    });

export function useStart() {
    const { uuid } = useApi();
    const client = useQueryClient();
    const [place] = usePlace();

    return useQuery(startOptions(client, uuid, place));
}

/** What is installed. */
export function useInstalled() {
    const api = useApi();
    const client = useQueryClient();

    return useQuery({
        queryKey: ['market', api.uuid, '/installed', null],
        queryFn: async () => {
            const said = await api.get<Installed>('/installed');
            if (said.updates) client.setQueryData(['market', api.uuid, '/updates', null], { updates: said.updates });
            return said;
        },
        staleTime: 20_000,
        gcTime: KEPT,
        retry: false,
    });
}

/** The list of what is installed looks at the server anew. When that is no longer what the page took it for, the page is read again. Used in one place only. */
export function useSameServer(here: Installed | undefined, at: number) {
    const { uuid } = useApi();
    const client = useQueryClient();
    const start = client.getQueryState<Start>(['market', uuid, '/', null]);
    const other = !!here && !!start?.data && start.data.seen !== here.setup && start.dataUpdatedAt < at && start.fetchStatus === 'idle';
    useEffect(() => {
        if (other) for (const path of ['/', '/filters', '/search', '/versions']) void client.invalidateQueries({ queryKey: ['market', uuid, path] });
    }, [other, client, uuid]);
}

/** Asks our own routes of the server that is open. */
export function useApi() {
    const { uuid } = useCurrentServerRequired().attributes;
    const base = address(uuid);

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
        gcTime: KEPT,
        placeholderData: options.keep ? keepPreviousData : undefined,
        refetchInterval: options.every ? (query) => options.every!(query.state.data) : false,
        retry: false,
    });
}

/** A folder that was put aside whole. needed: a way back that is still open leads through it. */
export interface KeptFolder {
    name: string;
    why: 'before' | 'after' | 'pack';
    size: number | null;
    at: string;
    needed: boolean;
}

/** After something has changed on the server: what the pages show about it is read again. */
export function useRefresh() {
    const { uuid } = useApi();
    const client = useQueryClient();

    return useCallback(() => {
        for (const path of ['/installed', '/updates', '/changes', '/kept', '/crossplay', '/addons', '/search', '/project', '/versions']) void client.invalidateQueries({ queryKey: ['market', uuid, path] });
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
    tab?: 'installed' | 'crossplay' | 'changes';
    source?: string;
    type?: Kind;
    q?: string;
    sort?: string;
    tag?: string;
    game?: string;
    loader?: string;
    all?: boolean;
    /** Mods only players need are listed as well. */
    both?: boolean;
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
        game: text('game'),
        loader: text('loader'),
        all: text('all') === 'true' || undefined,
        both: text('both') === 'true' || undefined,
        page: Number(text('page')) || undefined,
        project: text('project'),
    };
    const go = (next: Place, replace = false) => void navigate({ extension: 'market', screen: 'main', params: { id: params.id ?? '' }, search: Object.fromEntries(Object.entries(next).filter(([, value]) => value !== undefined && value !== '' && value !== false)), replace });

    return [place, go];
}
