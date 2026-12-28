import { Button, Checkbox, CopyOnClick, Dialog, Select } from '@pterodactyl/sdk';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useApi, useAsk, useStartChange, type CrossplayPort, type CrossplayState } from './api';
import { mark } from './mark';
import { beside, counted, Dot, Nothing, Out, Problem, useFormat, Waiting } from './parts';
import { useWords } from './words';

const NEW = 'new';

/** People of the Bedrock Edition on a server of the Java Edition: set up, checked, brought up to date and taken off in one place. */
export default function Crossplay() {
    const { t } = useWords();
    const state = useAsk<CrossplayState>('/crossplay', undefined, { stale: 20_000 });
    const [open, setOpen] = useState<'set' | 'off' | null>(null);

    if (state.isPending) return <Waiting rows={3} />;
    if (state.error) return <Problem error={state.error} again={() => void state.refetch()} />;
    const { on, stop, trouble, can, closed } = state.data;

    return (
        <section className='market-cross'>
            {trouble && (
                <p className='market-unfit'>
                    <Dot tone='busy' /> {t(`trouble.${trouble.why}`, counted(trouble.values))}
                </p>
            )}
            {closed && (on || !stop) && <p className='market-quiet'>{t('barred', { names: t('tabs.crossplay') })}</p>}
            {on ? (
                <>
                    {stop && <Stop stop={stop} />}
                    <Here state={state.data} onSet={() => setOpen('set')} onOff={() => setOpen('off')} />
                </>
            ) : stop ? (
                <Nothing title={t('cross.not_here')} text={t(`trouble.cross_${stop.why}`, stop.values)} />
            ) : (
                <Nothing title={t('cross.none')} text={t('cross.none_text')}>
                    {closed ? null : can.change ? <Button onClick={() => setOpen('set')}>{t('cross.set')}</Button> : <p className='market-quiet'>{t('cross.no_right')}</p>}
                </Nothing>
            )}
            <p className='market-quiet market-cross-about'>
                {t('cross.about')} <Out href='https://geysermc.org/wiki/geyser/'>{t('cross.guide')}</Out>
            </p>
            {open === 'set' && <Set state={state.data} onClose={() => setOpen(null)} />}
            {open === 'off' && on && <Off state={state.data} onClose={() => setOpen(null)} />}
        </section>
    );
}

function Stop({ stop }: { stop: NonNullable<CrossplayState['stop']> }) {
    const { t } = useWords();

    return (
        <p className='market-unfit'>
            <Dot tone='bad' /> {t(`trouble.cross_${stop.why}`, stop.values)}
        </p>
    );
}

function Here({ state, onSet, onOff }: { state: CrossplayState; onSet: () => void; onOff: () => void }) {
    const { t } = useWords();
    const format = useFormat();
    const api = useApi();
    const client = useQueryClient();
    const on = state.on!;
    const check = useMutation({ mutationFn: () => api.send<{ check: unknown }>('post', '/crossplay/check'), onSuccess: () => client.invalidateQueries({ queryKey: ['market', api.uuid, '/crossplay'] }) });
    const newer = on.files.some((file) => file.newer);
    const silent = !state.running ? 'off' : !on.check ? 'unasked' : on.check.ok ? 'fine' : 'silent';

    return (
        <>
            <div className='market-now'>
                <div className='market-now-words' role='status'>
                    <p className='market-now-title'>
                        <Dot tone={silent === 'fine' ? 'good' : silent === 'silent' || !on.port ? 'bad' : 'off'} /> {t(on.port ? `cross.${silent}` : 'cross.port_gone')}
                    </p>
                    <p className='market-quiet'>
                        {t(on.port ? `cross.${silent}_text` : 'cross.port_gone_text', { version: on.check?.version ?? '', port: on.port ?? 0 })}
                        {on.check && silent === 'fine' && <> {t('cross.asked', { when: format.ago(on.check.at) })}</>}
                    </p>
                    {check.error && <Problem error={check.error} />}
                </div>
                {state.can.check && on.port && (
                    <div className='market-now-acts'>
                        <Button size='small' isSecondary isLoading={check.isPending} disabled={check.isPending || !state.running} onClick={() => check.mutate()}>
                            {t('cross.check')}
                        </Button>
                    </div>
                )}
            </div>
            {on.port && on.host && (
                <div className='market-cross-box'>
                    <h3>{t('cross.join')}</h3>
                    <p className='market-quiet'>{t('cross.join_text')}</p>
                    <dl className='market-sums market-cross-join'>
                        <div>
                            <dt>{t('cross.address')}</dt>
                            <dd>
                                <CopyOnClick text={on.host}>
                                    <bdi>{on.host}</bdi>
                                </CopyOnClick>
                            </dd>
                        </div>
                        <div>
                            <dt>{t('cross.port')}</dt>
                            <dd>
                                <CopyOnClick text={String(on.port)}>
                                    <bdi>{on.port}</bdi>
                                </CopyOnClick>
                            </dd>
                        </div>
                    </dl>
                    <p className='market-quiet'>{t('cross.names')}</p>
                </div>
            )}
            <div className='market-group'>
                <h3>{t('cross.files')}</h3>
                <ul className='market-rows'>
                    {on.files.map((file) => (
                        <li key={file.role} className='market-change'>
                            <div>
                                <p className='market-now-title'>
                                    {t(`cross.roles.${file.role}`)} <bdi className='market-number'>{beside(file.version, file.build !== null && `b${file.build}`)}</bdi>
                                </p>
                                <p className='market-facts'>
                                    <bdi>{file.name}</bdi>
                                    {!file.here && <span>{t('cross.missing')}</span>}
                                </p>
                            </div>
                            {file.newer && (
                                <span className='market-new'>
                                    <Dot tone='busy' /> <bdi>{file.newer}</bdi>
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            </div>
            {state.can.change && (
                <div className='market-now-acts'>
                    {!state.stop && !state.trouble && !state.closed && (
                        <Button isSecondary={!newer} onClick={onSet}>
                            {t(newer ? 'update' : 'cross.change')}
                        </Button>
                    )}
                    <Button isSecondary onClick={onOff}>
                        {t('cross.off_go')}
                    </Button>
                </div>
            )}
        </>
    );
}

function Set({ state, onClose }: { state: CrossplayState; onClose: () => void }) {
    const { t, dir } = useWords();
    const { on, ports, files } = state;
    const free = state.new === null;
    // The port it has, the one somebody used for this before, a new one, and only then one that may belong to something else.
    const first = ports.find((one) => one.port === on?.port) ?? ports.find((one) => one.before);
    const [port, setPort] = useState(first ? String(first.id) : free ? NEW : ports[0] ? String(ports[0].id) : '');
    const may = state.can.start && (!state.running || state.can.stop);
    const [start, setStart] = useState(may);
    const go = useStartChange<{ port: number | null; start: boolean }>('post', () => '/crossplay', onClose);
    const name = (one: CrossplayPort) => beside(one.port, one.notes || null);
    const options = [...(free ? [{ value: NEW, label: t('cross.port_new') }] : []), ...ports.map((one) => ({ value: String(one.id), label: name(one) }))];

    return (
        <Dialog open onClose={onClose} title={t(on ? 'cross.change_title' : 'cross.set')} description={t('cross.set_text')}>
            <div ref={mark} dir={dir} className='market-plan'>
                <ul className='market-plan-items'>
                    {files.map((file) => (
                        <li key={file.role} className='market-plan-item market-cross-item'>
                            <div>
                                <strong>{file.title}</strong>
                                <span className='market-quiet'>{t(`cross.does.${file.role}`)}</span>
                                {file.old.length > 0 && !on && <span className='market-quiet'>{t('plan.replace', { name: file.old.join(', ') })}</span>}
                            </div>
                            <bdi className='market-size'>{file.number}</bdi>
                        </li>
                    ))}
                </ul>
                {state.remarks.length > 0 && (
                    <ul className='market-remarks'>
                        {state.remarks.map((one) => (
                            <li key={one}>
                                <Dot tone='busy' /> <span>{t(`cross.${one}`)}</span>
                            </li>
                        ))}
                    </ul>
                )}
                {options.length > 0 ? (
                    <div className='market-pack-version'>
                        <span className='market-pack-label' id='market-cross-port'>{t('cross.port_for')}</span>
                        <Select aria-labelledby='market-cross-port' value={port} onChange={(value) => setPort(String(value))} options={options} />
                        <p className='market-quiet'>{t(port === NEW ? 'cross.port_new_text' : 'cross.port_own_text')}</p>
                    </div>
                ) : (
                    <p className='market-unfit'>
                        <Dot tone='bad' /> {t(`cross.closed.${state.new}`)}
                    </p>
                )}
                <label className='market-pack-check'>
                    <Checkbox checked={start} disabled={!may} onChange={setStart} />
                    <span>{t(state.running ? 'cross.restart' : 'cross.start')}</span>
                </label>
                {!start && <p className='market-quiet'>{t('cross.later')}</p>}
                {go.error && <Problem error={go.error} />}
            </div>
            <Dialog.Footer>
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={go.isPending} disabled={go.isPending || port === ''} onClick={() => go.mutate({ port: port === NEW ? null : Number(port), start })}>
                    {t(on ? (on.files.some((file) => file.newer) ? 'update' : 'save') : 'cross.set')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

function Off({ state, onClose }: { state: CrossplayState; onClose: () => void }) {
    const { t, dir } = useWords();
    const others = state.on!.files.filter((file) => ['via', 'fabric-api'].includes(file.role) && file.here);
    const [keep, setKeep] = useState<string[]>(others.filter((file) => file.role === 'fabric-api').map((file) => file.role));
    const may = state.can.start;
    const [start, setStart] = useState(state.running && may);
    const go = useStartChange<{ keep: string[]; start: boolean }>('post', () => '/crossplay/off', onClose);
    const blocked = state.running && !state.can.stop;

    return (
        <Dialog open onClose={onClose} title={t('cross.off_title')} description={t('cross.off_say')}>
            <div ref={mark} dir={dir} className='market-plan'>
                {blocked && (
                    <p className='market-unfit'>
                        <Dot tone='bad' /> {t('pack.rights', { names: t('rights.control_stop') })}
                    </p>
                )}
                {others.map((file) => (
                    <label key={file.role} className='market-pack-check'>
                        <Checkbox checked={!keep.includes(file.role)} onChange={(on) => setKeep(on ? keep.filter((one) => one !== file.role) : [...keep, file.role])} />
                        <span>{t('cross.off_also', { name: t(`cross.roles.${file.role}`) })}</span>
                    </label>
                ))}
                <label className='market-pack-check'>
                    <Checkbox checked={start} disabled={!may} onChange={setStart} />
                    <span>{t('out.start')}</span>
                </label>
                {go.error && <Problem error={go.error} />}
            </div>
            <Dialog.Footer>
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={go.isPending} disabled={go.isPending || blocked} onClick={() => go.mutate({ keep, start })}>
                    {t('cross.off_go')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
