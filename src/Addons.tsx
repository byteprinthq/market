import { Button, Checkbox, Dialog, NamedIcon, ProgressBar, Select, Switch } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useApi, useAsk, useStartChange, type Addon, type AddonState, type Change, type Side } from './api';
import { mark } from './mark';
import { Dot, Nothing, Problem, useFormat, useTrouble, Waiting } from './parts';
import { useWords } from './words';

const SIDES: Side[] = ['behavior', 'resource'];
interface Draft {
    behavior: string[];
    resource: string[];
    required: boolean;
    beta: boolean;
}

/** The packs of a Bedrock server: which there are, which a world loads, and in which order. */
export default function Addons() {
    const { t } = useWords();
    const [world, setWorld] = useState<string | null>(null);
    const state = useAsk<AddonState>('/addons', world === null ? undefined : { world }, { stale: 20_000, keep: true });

    if (state.isPending) return <Waiting rows={5} />;
    if (state.error) return <Problem error={state.error} again={() => void state.refetch()} />;
    const { packs, worlds, can, closed } = state.data;

    return (
        <section className='market-addons'>
            <div className='market-bar'>
                <div className='market-addon-world'>
                    {worlds.length > 1 && <Select aria-label={t('pack.world')} value={state.data.world ?? ''} onChange={(value) => setWorld(String(value))} options={worlds.map((value) => ({ value, label: value }))} />}
                    <p className='market-quiet'>{state.data.world === null ? t('addons.no_world') : state.data.played !== null && state.data.world !== state.data.played ? t('addons.not_played', { name: state.data.played }) : t('addons.for_world', { name: state.data.world })}</p>
                </div>
                {can.install && !closed && <Upload most={state.data.most} />}
            </div>
            {closed && <p className='market-quiet'>{t('barred', { names: t('kinds.addon') })}</p>}
            {packs.length === 0 ? (
                <Nothing title={t('addons.none')} text={t('addons.none_text')} />
            ) : (
                <Packs key={`${state.data.world} ${JSON.stringify([state.data.on, state.data.required, state.data.beta, packs.length])}`} state={state.data} />
            )}
        </section>
    );
}

/** The archive goes straight to the node, as uploads of the panel do. Then the panel reads it, and says what is in it before anything changes. */
function Upload({ most }: { most: number }) {
    const { t } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const words = useTrouble();
    const [percent, setPercent] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);
    const stop = useRef<AbortController | null>(null);
    const field = useRef<HTMLInputElement>(null);
    useEffect(() => () => stop.current?.abort(), []);

    const send = async (file: File) => {
        setError(null);
        if (!/\.(mcpack|mcaddon|zip)$/i.test(file.name)) return setError(t('trouble.addon_ending', { name: file.name }));
        if (file.size > most * 1048576) return setError(t('trouble.too_big', { name: file.name, mb: most }));
        setPercent(0);
        try {
            const { url, folder } = await api.send<{ url: string; folder: string }>('post', '/addons/upload');
            stop.current = new AbortController();
            const signal = stop.current.signal;
            await new Promise<void>((resolve, reject) => {
                const request = new XMLHttpRequest();
                const body = new FormData();
                body.append('files', file, file.name);
                request.upload.onprogress = (event) => event.lengthComputable && setPercent((100 * event.loaded) / event.total);
                request.onload = () => (request.status < 300 ? resolve() : reject(new Error('upload')));
                request.onerror = () => reject(new Error('upload'));
                request.onabort = () => reject(new DOMException('', 'AbortError'));
                signal.addEventListener('abort', () => request.abort());
                request.open('POST', `${url}&directory=${encodeURIComponent(folder)}`);
                request.send(body);
            });
            const change = await api.send<Change>('post', '/addons', { folder, file: file.name });
            client.setQueryData(['market', api.uuid, `/changes/${change.id}`, null], change);
            client.setQueryData(['market', api.uuid, 'current'], change.id);
        } catch (cause) {
            if ((cause as Error).name !== 'AbortError') setError((cause as Error).message === 'upload' ? t('addons.upload_failed') : words(cause));
        }
        setPercent(null);
    };

    return (
        <div className='market-addon-upload'>
            {percent === null ? (
                <>
                    <input
                        ref={field}
                        type='file'
                        hidden
                        accept='.mcpack,.mcaddon,.zip'
                        onChange={(event) => {
                            const file = event.target.files?.[0];
                            event.target.value = '';
                            if (file) void send(file);
                        }}
                    />
                    <Button onClick={() => field.current?.click()}>{t('addons.upload')}</Button>
                </>
            ) : (
                <>
                    <ProgressBar tone='accent' value={percent} label={t('addons.uploading')} />
                    <Button size='small' isSecondary onClick={() => stop.current?.abort()}>
                        {t('cancel')}
                    </Button>
                </>
            )}
            {error && (
                <p className='market-error' role='alert'>
                    {error}
                </p>
            )}
        </div>
    );
}

function Packs({ state }: { state: AddonState }) {
    const { t } = useWords();
    const { packs, on, can } = state;
    const there = (side: Side) => on[side].filter((id) => state.more || packs.some((one) => one.type === side && one.id === id));
    const before: Draft = { behavior: there('behavior'), resource: there('resource'), required: state.required, beta: state.beta };
    const [draft, setDraft] = useState(before);
    const [removing, setRemoving] = useState<Addon | null>(null);
    const [saving, setSaving] = useState(false);
    const changed = JSON.stringify(draft) !== JSON.stringify(before);
    const may = can.manage && state.world !== null;

    /** A pack brings what it needs along: half an add-on is what most people stumble over. */
    const turn = (pack: Addon, wanted: boolean) => {
        const next = { ...draft, behavior: [...draft.behavior], resource: [...draft.resource] };
        const put = (one: Addon) => {
            if (one.id === null || next[one.type].includes(one.id)) return;
            next[one.type].unshift(one.id);
            for (const need of one.needs) {
                const other = packs.find((some) => some.id === need.id);
                if (other) put(other);
            }
        };
        if (wanted) put(pack);
        else next[pack.type] = next[pack.type].filter((id) => id !== pack.id);
        setDraft(next);
    };
    const move = (pack: Addon, by: -1 | 1) => {
        const list = [...draft[pack.type]];
        const at = list.indexOf(pack.id!);
        [list[at], list[at + by]] = [list[at + by], list[at]];
        setDraft({ ...draft, [pack.type]: list });
    };
    const loaded = packs.filter((one) => one.id !== null && draft[one.type].includes(one.id));
    const lacks = loaded.flatMap((one) => one.needs.filter((need) => !loaded.some((some) => some.id === need.id)).map(() => one.name));
    const beta = !draft.beta && loaded.filter((one) => one.beta).map((one) => one.name);

    return (
        <>
            {state.lost.length > 0 && (
                <p className='market-unfit'>
                    <Dot tone='bad' /> {t('addons.lost', { count: state.lost.length })}
                </p>
            )}
            {lacks.length > 0 && (
                <p className='market-unfit'>
                    <Dot tone='busy' /> {t('addons.lacks', { names: [...new Set(lacks)].join(', ') })}
                </p>
            )}
            {beta && beta.length > 0 && (
                <p className='market-unfit'>
                    <Dot tone='busy' /> {t('addons.wants_beta', { names: beta.join(', ') })}
                </p>
            )}
            {SIDES.map((side) => {
                const all = packs.filter((one) => one.type === side);
                if (all.length === 0) return null;
                const order = draft[side];
                const sorted = [...all].sort((a, b) => (order.indexOf(a.id ?? '') + 1 || 9999) - (order.indexOf(b.id ?? '') + 1 || 9999) || a.name.localeCompare(b.name));

                return (
                    <div key={side} className='market-group'>
                        <h3>{t(`addons.${side}`)}</h3>
                        {order.length > 1 && <p className='market-quiet'>{t('addons.order')}</p>}
                        <ul className='market-rows'>
                            {sorted.map((pack) => {
                                const at = pack.id === null ? -1 : order.indexOf(pack.id);

                                return (
                                    <li key={pack.path} className='market-change' data-off={at < 0}>
                                        <div>
                                            <p className='market-now-title'>
                                                <bdi>{pack.name}</bdi> <bdi className='market-number'>{pack.version}</bdi>
                                            </p>
                                            {pack.text && <p className='market-quiet'>{pack.text}</p>}
                                            <p className='market-facts'>
                                                <bdi>{pack.folder}</bdi>
                                                {pack.world && <span>{t('addons.in_world')}</span>}
                                                {pack.script && <span>{t('addons.script')}</span>}
                                                {pack.min && <span>{t('addons.from', { version: pack.min })}</span>}
                                                {pack.broken && <span>{t('addons.broken')}</span>}
                                                {pack.twice && <span>{t('addons.twice')}</span>}
                                            </p>
                                        </div>
                                        <div className='market-file-acts'>
                                            {may && at >= 0 && order.length > 1 && (
                                                <>
                                                    <button type='button' className='market-icon-button' disabled={at === 0} aria-label={t('addons.up', { name: pack.name })} title={t('addons.up_short')} onClick={() => move(pack, -1)}>
                                                        <NamedIcon name='chevron-up' size={17} aria-hidden />
                                                    </button>
                                                    <button type='button' className='market-icon-button' disabled={at === order.length - 1} aria-label={t('addons.down', { name: pack.name })} title={t('addons.down_short')} onClick={() => move(pack, 1)}>
                                                        <NamedIcon name='chevron-down' size={17} aria-hidden />
                                                    </button>
                                                </>
                                            )}
                                            {!pack.broken && !pack.twice && <Switch checked={at >= 0} disabled={!may} onChange={(value) => turn(pack, value)} aria-label={t('use', { name: pack.name })} />}
                                            {can.manage && (
                                                <button type='button' className='market-icon-button' aria-label={t('remove_name', { name: pack.name })} title={t('remove')} onClick={() => setRemoving(pack)}>
                                                    <NamedIcon name='trash-2' size={17} aria-hidden />
                                                </button>
                                            )}
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                );
            })}
            {state.more && <p className='market-quiet'>{t('addons.more')}</p>}
            {state.world !== null && (
                <div className='market-group'>
                    <h3>{t('addons.settings')}</h3>
                    <ul className='market-rows'>
                        <li className='market-change'>
                            <div>
                                <p className='market-now-title'>{t('addons.required')}</p>
                                <p className='market-quiet'>{t('addons.required_text')}</p>
                            </div>
                            <Switch checked={draft.required} disabled={!may} onChange={(required) => setDraft({ ...draft, required })} aria-label={t('addons.required')} />
                        </li>
                        <li className='market-change'>
                            <div>
                                <p className='market-now-title'>{t('addons.beta')}</p>
                                <p className='market-quiet'>{t('addons.beta_text')}</p>
                            </div>
                            <Switch checked={draft.beta} disabled={!may} onChange={(value) => setDraft({ ...draft, beta: value })} aria-label={t('addons.beta')} />
                        </li>
                    </ul>
                </div>
            )}
            {changed && (
                <div className='market-now market-addon-save'>
                    <p className='market-now-title'>{t('addons.unsaved')}</p>
                    <div className='market-now-acts'>
                        <Button size='small' isSecondary onClick={() => setDraft(before)}>
                            {t('addons.reset')}
                        </Button>
                        <Button size='small' onClick={() => setSaving(true)}>
                            {t('save')}
                        </Button>
                    </div>
                </div>
            )}
            {saving && <Save state={state} draft={draft} onClose={() => setSaving(false)} />}
            {removing && <Remove pack={removing} onClose={() => setRemoving(null)} />}
        </>
    );
}

/** One switch about the server itself, the same words wherever packs change. */
function Restart({ state, on, set, off }: { state: Pick<AddonState, 'running' | 'can'>; on: boolean; set: (on: boolean) => void; off: boolean }) {
    const { t } = useWords();
    const may = state.can.start && (!state.running || state.can.stop);

    return (
        <>
            <label className='market-pack-check'>
                <Checkbox checked={on && may} disabled={!may} onChange={set} />
                <span>{t(state.running ? 'addons.restart' : 'addons.start')}</span>
            </label>
            {state.running && !(on && may) && <p className='market-quiet'>{t(off ? 'trouble.addon_off' : 'addons.later')}</p>}
        </>
    );
}

function Save({ state, draft, onClose }: { state: AddonState; draft: Draft; onClose: () => void }) {
    const { t, dir } = useWords();
    const [start, setStart] = useState(state.running && state.can.start && state.can.stop);
    const go = useStartChange<Draft & { world: string; start: boolean }>('put', () => '/addons', onClose);
    const level = draft.beta !== state.beta;

    return (
        <Dialog open onClose={onClose} title={t('addons.save_title', { name: state.world! })} description={t('addons.save_text')}>
            <div ref={mark} dir={dir} className='market-plan'>
                {level && draft.beta && (
                    <p className='market-unfit'>
                        <Dot tone='busy' /> {t('addons.beta_warning')}
                    </p>
                )}
                <Restart state={state} on={start} set={setStart} off={level} />
                {go.error && <Problem error={go.error} />}
            </div>
            <Dialog.Footer>
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={go.isPending} disabled={go.isPending || (level && state.running && !start)} onClick={() => go.mutate({ ...draft, world: state.world!, start })}>
                    {t('save')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

function Remove({ pack, onClose }: { pack: Addon; onClose: () => void }) {
    const { t, dir } = useWords();
    const go = useStartChange<{ paths: string[] }>('post', () => '/addons/remove', onClose);

    return (
        <Dialog open onClose={onClose} title={t('remove_title', { name: pack.name })} description={t('addons.remove_text')}>
            <div ref={mark} dir={dir} className='market-plan'>{go.error && <Problem error={go.error} />}</div>
            <Dialog.Footer>
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={go.isPending} disabled={go.isPending} onClick={() => go.mutate({ paths: [pack.path] })}>
                    {t('remove')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

/** What was found in an archive, before anything on the server changes. */
export function AddonReview({ change, onClose, onDrop }: { change: Change; onClose: () => void; onDrop: () => void }) {
    const { t, dir } = useWords();
    const format = useFormat();
    const api = useApi();
    const state = useAsk<AddonState>('/addons', undefined, { stale: 5_000 });
    const packs = change.about.review?.packs ?? [];
    const [chosen, setChosen] = useState(packs.filter((one, at) => one.fits && packs.findIndex((other) => other.type === one.type && other.id === one.id) === at).map((one) => one.key));
    const [world, setWorld] = useState<string | null | undefined>(undefined);
    const [beta, setBeta] = useState(true);
    const [start, setStart] = useState(true);
    const [dropping, setDropping] = useState(false);
    const go = useStartChange<object>('post', () => `/addons/${change.id}`, onClose);
    const worlds = state.data?.worlds ?? [];
    const into = world === undefined ? (state.data?.played ?? worlds[0] ?? null) : world;
    const wants = packs.some((one) => chosen.includes(one.key) && one.beta) && into !== null && !(into === state.data?.world && state.data.beta);
    const may = !!state.data && state.data.can.start && (!state.data.running || state.data.can.stop);
    const run = start && may && !!state.data?.running;

    return (
        <Dialog open onClose={onClose} title={t('addons.review', { name: change.about.title })} description={t('addons.review_text')}>
            <div ref={mark} dir={dir} className='market-plan'>
                <ul className='market-plan-items'>
                    {packs.map((one) => (
                        <li key={one.key} className='market-plan-item market-addon-item'>
                            <Checkbox checked={chosen.includes(one.key)} disabled={!one.fits} aria-label={t('use', { name: one.name })} onChange={(on) => setChosen(on ? [...chosen, one.key] : chosen.filter((key) => key !== one.key))} />
                            <div>
                                <strong>
                                    <bdi>{one.name}</bdi>
                                </strong>
                                <span className='market-quiet'>
                                    {t(`addons.type.${one.type}`)}, {one.here === null || one.here === one.version ? <bdi>{one.version}</bdi> : t(one.older ? 'plan.back_to' : 'plan.from_to', { from: one.here, to: one.version })}
                                </span>
                                {one.here !== null && one.here === one.version && <span className='market-quiet'>{t('addons.same')}</span>}
                                {!one.fits && <span className='market-quiet'>{t(`addons.unfit.${one.type}`)}</span>}
                                {one.newer && (
                                    <span className='market-quiet'>
                                        <Dot tone='bad' /> {t('addons.newer', { version: one.min })}
                                    </span>
                                )}
                                {one.needs.length > 0 && (
                                    <span className='market-quiet'>
                                        <Dot tone='bad' /> {t('addons.needs', { count: one.needs.length })}
                                    </span>
                                )}
                            </div>
                            <span className='market-size'>{format.size(one.bytes)}</span>
                        </li>
                    ))}
                </ul>
                {state.isPending ? (
                    <Waiting rows={1} />
                ) : state.error ? (
                    <Problem error={state.error} again={() => void state.refetch()} />
                ) : (
                    <>
                        {worlds.length > 0 && (
                            <div className='market-pack-version'>
                                <span className='market-pack-label' id='market-addon-world'>{t('addons.into')}</span>
                                <Select aria-labelledby='market-addon-world' value={into ?? ''} onChange={(value) => setWorld(value === '' ? null : String(value))} options={[...worlds.map((value) => ({ value, label: value })), { value: '', label: t('addons.into_none') }]} />
                            </div>
                        )}
                        {wants && (
                            <label className='market-pack-check'>
                                <Checkbox checked={beta} onChange={setBeta} />
                                <span>
                                    {t('addons.beta_with')} <span className='market-quiet'>{t('addons.beta_warning')}</span>
                                </span>
                            </label>
                        )}
                        <Restart state={state.data} on={start} set={setStart} off={wants && beta} />
                    </>
                )}
                {go.error && <Problem error={go.error} />}
            </div>
            <Dialog.Footer>
                <Button
                    isSecondary
                    disabled={dropping || go.isPending}
                    onClick={async () => {
                        setDropping(true);
                        try {
                            await api.send('delete', `/packs/${change.id}`);
                        } finally {
                            onDrop();
                        }
                    }}
                >
                    {t('pack.drop')}
                </Button>
                <Button isLoading={go.isPending} disabled={!state.data || chosen.length === 0 || go.isPending || dropping || (wants && beta && !!state.data?.running && !run)} onClick={() => go.mutate({ packs: chosen, world: into, beta: wants && beta, start: run })}>
                    {t('install')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
