import { Button, Checkbox, Dialog, Select } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { useApi, useAsk, useStartChange, useStart, type Move, type Plan, type Wanted } from './api';
import { Dot, Out, Picture, Problem, useFormat, useTrouble, Waiting } from './parts';
import { mark } from './mark';
import { Restarting } from './Several';
import { useWords } from './words';

/** The button that installs something: a pack is read first, everything else opens the plan. */
export function Install({ one, name, small, words, disabled }: { one: Wanted; name: string; small?: boolean; words?: string; disabled?: boolean }) {
    const { t } = useWords();
    const [open, setOpen] = useState(false);
    const trouble = useTrouble();
    const pack = useStartChange<{ source: string; project: string; version?: string | null }>('post', () => '/packs');

    return (
        <>
            <Button
                size={small ? 'small' : undefined}
                className='market-install'
                aria-label={`${words ?? t('install')}: ${name}`}
                isLoading={pack.isPending}
                disabled={disabled || pack.isPending}
                onClick={() => {
                    if (one.type === 'modpack') {
                        pack.mutate({ source: one.source, project: one.project, version: one.version });
                        document.querySelector('.market-tabs')?.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
                    } else setOpen(true);
                }}
            >
                {words ?? t('install')}
            </Button>
            {pack.error && (
                <p className='market-error' role='alert'>
                    {trouble(pack.error)}
                </p>
            )}
            {open && <PlanDialog wanted={[one]} onClose={() => setOpen(false)} />}
        </>
    );
}

/** Mods for software the server does not have: what happens to it before they come. */
function Moving({ move }: { move: Move }) {
    const { t } = useWords();

    return (
        <div className='market-moving'>
            {move.to && <p>{t('move.text', { from: move.from, to: `${move.to.name} ${move.to.version}` })}</p>}
            <ul className='market-remarks'>
                <li>{t('move.stops')}</li>
                {move.world && <li>{t(move.world === 'fresh' ? 'pack.world_fresh_text' : 'pack.world_along_text')}</li>}
                {move.folders.length > 0 && <li>{t('pack.folders', { names: move.folders.join(', ') })}</li>}
                {move.java?.needs && <li>Java {move.java.needs}</li>}
                {move.stops.map((stop) => (
                    <li key={stop.code}>
                        <Dot tone='bad' /> {stop.text}
                    </li>
                ))}
                {move.rights.length > 0 && (
                    <li>
                        <Dot tone='bad' /> {t('pack.rights', { names: move.rights.join(', ') })}
                    </li>
                )}
                {move.how && move.to && (
                    <li>
                        <Dot tone='bad' /> {t(`trouble.${move.how}`, { software: move.to.name })}
                    </li>
                )}
            </ul>
        </div>
    );
}

/** Everything that would happen, before it happens. */
export function PlanDialog({ wanted, into, to, onClose, onStarted }: { to?: string; wanted: Wanted[]; into?: string; onClose: () => void; onStarted?: () => void }) {
    const { t, dir } = useWords();
    const api = useApi();
    const format = useFormat();
    const trouble = useTrouble();
    const [extra, setExtra] = useState<Wanted[]>([]);
    const [agreed, setAgreed] = useState<string[]>([]);
    const [keep, setKeep] = useState<string[]>([]);
    const [restart, setRestart] = useState(false);
    const page = useStart();
    const items = [...wanted, ...extra];
    const worlds = useAsk<{ worlds: string[] }>('/worlds', undefined, { stale: 300_000, enabled: wanted.some((one) => one.type === 'datapack') });
    const [world, setWorld] = useState<string | null>(into ?? null);
    const main = worlds.data?.worlds[0];
    const plan = useQuery({ queryKey: ['market', api.uuid, '/plan', items, world, keep, to], queryFn: () => api.send<Plan>('post', '/plan', { items, world, keep, to }), placeholderData: keepPreviousData, staleTime: 0, gcTime: 0, retry: false });
    const start = useStartChange<{ items: Wanted[]; world: string | null; key: string; agreed: string[]; keep: string[]; restart: boolean; to?: string }>('post', () => '/install', () => {
        onStarted?.();
        onClose();
    });
    const changed = (start.error as { response?: { data?: { trouble?: string } } } | null)?.response?.data?.trouble === 'changed';
    const todo = plan.data?.items.filter((item) => item.does !== 'same') ?? [];
    const move = plan.data?.move;
    const blocked = !move || move.how !== null || move.stops.length > 0 || move.rights.length > 0;
    const open = todo.filter((item) => item.there !== null && !agreed.includes(item.there));
    // Offers stay in the list when they are ticked, so they can be unticked again.
    const [offers, setOffers] = useState<Plan['offers']>([]);
    const seen = [...offers, ...(plan.data?.offers ?? []).filter((offer) => !offers.some((one) => one.project === offer.project))];

    return (
        <Dialog open onClose={onClose} title={wanted.length === 1 && plan.data?.items[0] ? t(plan.data.items[0].older ? 'plan.older_one' : plan.data.items[0].does === 'update' ? 'plan.update_one' : 'plan.install_one', { name: plan.data.items[0].title }) : t('plan.title')}>
            <div ref={mark} dir={dir} className='market-plan' data-old={plan.isPlaceholderData}>
                {(worlds.data?.worlds.length ?? 0) > 1 && (
                    <div className='market-pack-version'>
                        <span className='market-pack-label'>{t('pack.world')}</span>
                        <Select value={world ?? main!} onChange={(value) => setWorld(value === main ? null : String(value))} options={worlds.data!.worlds.map((value) => ({ value, label: value }))} />
                        {world !== null && <p className='market-quiet'>{t('plan.other_world', { world: main! })}</p>}
                    </div>
                )}
                {plan.isPending ? (
                    <Waiting rows={3} />
                ) : plan.error ? (
                    <Problem error={plan.error} again={() => void plan.refetch()} />
                ) : (
                    <>
                        {move && <Moving move={move} />}
                        <ul className='market-plan-items'>
                            {plan.data.items.map((item) => (
                                <li key={`${item.source}:${item.project}`} className='market-plan-item' data-does={item.does}>
                                    <Picture src={item.icon} size={36} />
                                    <div>
                                        <strong>{item.title}</strong>
                                        <span className='market-quiet'>
                                            {item.does === 'same' ? t('plan.same', { version: item.number }) : item.was === item.number ? t('plan.again', { version: item.number }) : item.was ? t(item.older ? 'plan.back_to' : 'plan.from_to', { from: item.was, to: item.number }) : <bdi>{item.number}</bdi>}
                                            {item.for && <> {t('plan.for', { name: item.for })}</>}
                                        </span>
                                        {item.does !== 'same' && !item.checked && <span className='market-quiet'>{t('plan.unchecked')}</span>}
                                        {item.type === 'resourcepack' && <span className='market-quiet'>{t('plan.resourcepack')}</span>}
                                    </div>
                                    {item.does !== 'same' && item.size > 0 && <span className='market-size'>{format.size(item.size)}</span>}
                                </li>
                            ))}
                        </ul>
                        {todo.some((item) => item.older) && (
                            <p className='market-older'>
                                <Dot tone='busy' /> {t('plan.older_text')}
                            </p>
                        )}
                        {plan.data.remarks.length > 0 && (
                            <ul className='market-remarks'>
                                {plan.data.remarks.map((remark, at) => (
                                    <li key={at}>
                                        <Dot tone='busy' />
                                        <span>
                                            {t(`remarks.${remark.code}`, remark.values)} {remark.link && <Out href={remark.link}>{t('to_page')}</Out>}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {plan.data.only.length > 0 && (
                            <fieldset className='market-offers'>
                                <legend>{t('only.title')}</legend>
                                <p className='market-quiet'>{t('only.text')}</p>
                                {plan.data.only.map((one) => (
                                    <label key={one.key}>
                                        <Checkbox checked={keep.includes(one.key)} onChange={(on) => setKeep(on ? [...keep, one.key] : keep.filter((key) => key !== one.key))} />
                                        <span>{t('only.keep', { name: one.title })}</span>
                                    </label>
                                ))}
                            </fieldset>
                        )}
                        {seen.length > 0 && (
                            <fieldset className='market-offers'>
                                <legend>{t('plan.offers')}</legend>
                                {seen.map((offer) => (
                                    <label key={offer.project}>
                                        <Checkbox
                                            checked={extra.some((one) => one.project === offer.project)}
                                            onChange={(on) => {
                                                setOffers(seen);
                                                setExtra(on ? [...extra, { source: offer.source, project: offer.project, type: offer.type }] : extra.filter((one) => one.project !== offer.project));
                                            }}
                                        />
                                        <span>
                                            <strong>{offer.title}</strong>
                                            <span className='market-quiet'>{offer.text}</span>
                                        </span>
                                    </label>
                                ))}
                            </fieldset>
                        )}
                        {todo.some((item) => item.there !== null) && (
                            <fieldset className='market-offers'>
                                <legend>{t('plan.there')}</legend>
                                {todo
                                    .filter((item) => item.there !== null)
                                    .map((item) => (
                                        <label key={item.there}>
                                            <Checkbox checked={agreed.includes(item.there!)} onChange={(on) => setAgreed(on ? [...agreed, item.there!] : agreed.filter((name) => name !== item.there))} />
                                            <span>{t('plan.replace', { name: item.there! })}</span>
                                        </label>
                                    ))}
                            </fieldset>
                        )}
                        {page.data?.can.restart && todo.length > 0 && <Restarting on={restart} set={setRestart} />}
                        {start.error && (
                            <p className='market-error' role='alert'>
                                {trouble(start.error)}
                            </p>
                        )}
                    </>
                )}
            </div>
            <Dialog.Footer>
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                {changed ? (
                    <Button
                        onClick={() => {
                            start.reset();
                            void plan.refetch();
                        }}
                    >
                        {t('plan.look_again')}
                    </Button>
                ) : (
                    <Button isLoading={start.isPending} disabled={start.isPending || plan.isPlaceholderData || todo.length === 0 || open.length > 0 || (!!to && blocked)} onClick={() => start.mutate({ items, world, key: plan.data!.key, agreed, keep, restart, to })}>
                        {todo.length === 1 && todo[0].older ? t('plan.older_go') : todo.length > 0 && todo.every((item) => item.does === 'update') ? t('update') : todo.length > 1 ? t('plan.install_count', { count: todo.length }) : t('install')}
                    </Button>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}

