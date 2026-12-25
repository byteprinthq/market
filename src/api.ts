import { http, useCurrentServerRequired, usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { keepPreviousData, queryOptions, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useRef } from 'react';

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
    sources: { id: string; name: string; types: Kind[]; sorts: string[] }[];
    can: { install: boolean; manage: boolean; packs: boolean; backup: boolean };
    change: string | null;
    software: Record<string, string>;
    /** The largest file Plans allows, in MB; 0 is no limit of the plan. */
    up_to: number;
    /** Kinds and sources that fit this server but its plan leaves out. */
    barred: { kinds: Kind[]; sources: string[] };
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

const address = (server: string) => `/api/client/servers/${server}/extensions/market`;

/** What was read stays for half an hour: who comes back sees it at once, and it is renewed behind that. */
const KEPT = 1_800_000;

const firstOf = ({ tab, project, all, ...place }: Place) => ({ ...place, tab, project, all: all ? 1 : undefined });

type Away = { status?: number; data?: { trouble?: string } };
/** Said by the web server, because the panel did not answer. A source that does not answer is something else: then we say so ourselves. */
export const away = ({ status, data }: Away): boolean => [502, 503, 504].includes(status ?? 0) && !data?.trouble;
/** The panel was away for a moment (it is restarted, or the line was cut): asked again twice, instead of a page that has given up. What it refuses is not asked again. */
export const patient = {
    retry: (times: number, error: Error) => {
        const { code, response } = error as { code?: string; response?: Away & { status?: number } };
        return times < 2 && (response ? away(response) : code === 'ERR_NETWORK');
    },
    retryDelay: (times: number) => 1000 * (times + 1),
};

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
        ...patient,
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
        ...patient,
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
        ...patient,
    });
}

type Which = { source: string; type: Kind; id?: string };
/** What a list has already said about a project: its page begins with that. */
export function useKnown({ source, id }: Which): Hit | undefined {
    const { uuid } = useApi();
    const client = useQueryClient();

    return client.getQueriesData<{ hits: Hit[] }>({ queryKey: ['market', uuid, '/search'] }).flatMap(([, found]) => found?.hits ?? []).find((hit) => hit.source === source && hit.id === id);
}

/** Somebody is about to open a project: what its page needs is on its way before it is asked for. */
export function useSoon(which: Which) {
    const api = useApi();
    const client = useQueryClient();
    const rest = useRef<ReturnType<typeof setTimeout>>(undefined);
    useEffect(() => () => clearTimeout(rest.current), []);
    const fetch = () => {
        for (const [path, params, staleTime] of [['/project', which, 600_000], ['/versions', { ...which, fitting: 1 }, 300_000]] as const)
            void client.prefetchQuery({ queryKey: ['market', api.uuid, path, params], queryFn: () => api.get(path, params), staleTime, gcTime: KEPT, ...patient });
    };

    return {
        // Only passing by is no wish.
        onPointerEnter: (event: { pointerType: string }) => {
            if (event.pointerType === 'mouse') rest.current = setTimeout(fetch, 120);
        },
        onPointerLeave: () => clearTimeout(rest.current),
        onPointerDown: fetch,
    };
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
