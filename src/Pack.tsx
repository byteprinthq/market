import { Button, Checkbox, Dialog, Select } from '@pterodactyl/sdk';
import { useState, type ReactNode } from 'react';
import { useApi, useAsk, useStartChange, type Change, type Move, type NoBackup, type OnServer, type Out as Off, type Start, type Version } from './api';
import { Dot, Nothing, Out, Picture, Problem, Segments, useFormat, Waiting, beside } from './parts';
import { EggsLink, VersionsLink } from './Page';
import { Install } from './Plan';
import { mark } from './mark';
import { useWords } from './words';

const GB = (mb: number) => Math.round((mb / 1024) * 10) / 10;

/** The one summary before a pack goes on a server. Nothing has happened until its button is pressed. */
export function PackReview({ change, start, onClose, onDrop }: { change: Change; start: Start; onClose: () => void; onDrop: () => void }) {
    const { t, dir } = useWords();
    const api = useApi();
    const format = useFormat();
    const review = change.about.review!;
    const { source = 'modrinth', project, version } = change.about;
    const [world, setWorld] = useState<'along' | 'fresh'>('along');
    const [aside, setAside] = useState(!review.from);
    const [backup, setBackup] = useState(start.can.backup);
    const [run, setRun] = useState(true);
    const [clean, setClean] = useState(false);
    const [guard, setGuard] = useState(false);
    const [keep, setKeep] = useState<string[]>([]);
    const [theirs, setTheirs] = useState(false);
    const [unfit, setUnfit] = useState(false);
    const [tight, setTight] = useState(false);
    const [dropping, setDropping] = useState(false);
    const move = useAsk<Move>(`/packs/${change.id}`, { world }, { keep: true, stale: 0, every: (now) => (now?.stops.some((stop) => stop.code === 'reading') ? 2500 : false) });
    const versions = useAsk<{ versions: Version[] }>('/versions', { source, type: 'modpack', id: project, fitting: 0 }, { stale: 300_000, enabled: !!project });
    const other = useStartChange<{ source: string; project: string; version: string }>('post', () => '/packs');
    const go = useStartChange<Record<string, unknown>>('post', () => `/packs/${change.id}`, onClose);
    const plan = move.data;
    const fresh = plan?.older || world === 'fresh';
    const loader = review.loader ? (start.software[review.loader] ?? review.loader) : t('pack.any');
    const ready = !!plan && !move.isPlaceholderData && plan.stops.length === 0 && plan.rights.length === 0 && (!plan.how || unfit) && (!plan.memory.tight || tight) && (!plan.older || world === 'fresh');
    const starts = review.byhand.length === 0 && !plan?.how;

    return (
        <Dialog open onClose={onClose} title={t(review.from ? 'pack.title_update' : 'pack.title', { name: change.about.title })} description={t('pack.text')}>
            <div ref={mark} dir={dir} className='market-plan market-pack'>
                {(versions.data?.versions.length ?? 0) > 1 && (
                    <div className='market-pack-version'>
                        <span className='market-pack-label'>{t('pack.version')}</span>
                        <Select
                            value={version ?? versions.data!.versions.find((one) => one.number === review.number)?.id ?? ''}
                            disabled={other.isPending || go.isPending}
                            onChange={(value) => other.mutate({ source, project: project!, version: String(value) })}
                            options={versions.data!.versions.filter((one) => !one.away).map((one) => ({ value: one.id, label: beside(one.number, one.range, one.channel !== 'release' && t(`channels.${one.channel}`)) }))}
                        />
                    </div>
                )}
                {other.error && <Problem error={other.error} />}
                {move.isPending ? (
                    <Waiting rows={4} />
                ) : move.error ? (
                    <Problem error={move.error} again={() => void move.refetch()} />
                ) : (
                    plan && (
                        <>
                            {plan.stops.map((stop) => (
                                <p key={stop.code} className='market-unfit'>
                                    <Dot tone='bad' /> {stop.text}
                                </p>
                            ))}
                            {plan.rights.length > 0 && (
                                <p className='market-unfit'>
                                    <Dot tone='bad' /> {t('pack.rights', { names: plan.rights.join(', ') })}
                                </p>
                            )}
                            {plan.how && (
                                <div className='market-unfit'>
                                    <p>
                                        <Dot tone='bad' /> {t('pack.needs', { needs: [loader, review.loader_version].filter(Boolean).join(' '), game: review.game ?? '?', have: plan.from })}
                                    </p>
                                    <p className='market-quiet'>{t(`trouble.${plan.how}`, { software: loader })}</p>
                                    {plan.how.startsWith('egg_') ? <EggsLink none={plan.how === 'egg_none'} /> : <VersionsLink />}
                                    <Choice on={unfit} set={setUnfit} words={t('pack.unfit')} />
                                </div>
                            )}
                            <dl className='market-pack-facts'>
                                <Line name={t('pack.runs')}>
                                    <bdi>{plan.change && plan.to ? `${plan.to.name} ${plan.to.version}` : plan.from}</bdi>
                                    <small>
                                        {beside(plan.change && t('pack.instead', { name: plan.from }), plan.change && plan.to?.build && t('pack.build', { build: plan.to.build }), plan.java?.needs && `Java ${plan.java.needs}`)}
                                    </small>
                                    {plan.egg && <small>{t('pack.egg', { name: plan.egg })}</small>}
                                </Line>
                                {plan.world && plan.world !== 'as_is' && (
                                    <Line name={t('pack.world')}>
                                        {plan.older ? (
                                            <>
                                                {t('pack.world_older', { held: plan.held ?? '?', game: review.game ?? '?' })}
                                                <label className='market-pack-check'>
                                                    <Checkbox checked={world === 'fresh'} onChange={(on) => setWorld(on ? 'fresh' : 'along')} />
                                                    <span>{t('pack.world_fresh_yes')}</span>
                                                </label>
                                            </>
                                        ) : (
                                            <>
                                                <Segments label={t('pack.world')} value={world} options={[{ value: 'along', label: t('pack.world_along') }, { value: 'fresh', label: t('pack.world_fresh') }]} onChange={setWorld} />
                                                <small>{t(fresh ? 'pack.world_fresh_text' : 'pack.world_along_text')}</small>
                                                {!fresh && plan.apart.length > 0 && <small>{t('pack.world_apart')}</small>}
                                            </>
                                        )}
                                    </Line>
                                )}
                                {plan.folders.length > 0 && <Line name={t(plan.folders.includes('plugins') ? 'kinds.plugin' : 'kinds.mod')}>{t('pack.folders', { names: plan.folders.join(', ') })}</Line>}
                                <Line name={t('pack.memory')}>
                                    {plan.memory.has > 0 ? t('pack.memory_has', { wants: GB(plan.memory.wants), has: GB(plan.memory.has) }) : t('pack.memory_free', { wants: GB(plan.memory.wants) })}
                                    {plan.memory.tight && <Choice on={tight} set={setTight} words={t('pack.tight', { has: GB(plan.memory.has) })} tone='bad' />}
                                </Line>
                            </dl>
                            <fieldset className='market-offers'>
                                <legend className='market-hidden'>{t('pack.choices')}</legend>
                                {start.can.backup && <Backup why={plan.no_backup} on={backup} set={setBackup} />}
                                {starts && <Choice on={run} set={setRun} words={t('pack.start')} />}
                                {starts && run && start.can.restart && <Choice on={guard} set={setGuard} words={t('guard.pack')} />}
                                <Choice on={clean} set={setClean} words={t('pack.clean')} />
                                {!clean && review.mine.length > 0 && (
                                    <>
                                        <Choice on={!theirs} set={(on) => setTheirs(!on)} words={t('pack.mine', { count: review.mine.length })} />
                                        <Names title={t('pack.mine_which')} names={review.mine} />
                                    </>
                                )}
                                {!clean && review.others > 0 && !plan.folders.includes('mods') && (
                                    <>
                                        <Choice on={aside} set={setAside} words={t('pack.aside', { count: review.others })} />
                                        <Names title={t('pack.aside_which')} names={review.other_names} />
                                    </>
                                )}
                            </fieldset>
                            <ul className='market-remarks'>
                                {!plan.how && <li>{t('pack.takes')}</li>}
                                {!plan.how && <li>{t('pack.all_back')}</li>}
                                {review.from && <li>{t('pack.update', { from: review.from, to: review.number, count: review.same })}</li>}
                                {review.before && review.outdated > 0 && <li>{t('pack.outdated', { name: review.before, count: review.outdated })}</li>}
                                {review.missed.length > 0 && (
                                    <li>
                                        <Names title={t('pack.missed', { count: review.missed.length })} names={review.missed} />
                                    </li>
                                )}
                                {review.left.length > 0 && <li>{t('pack.left', { names: review.left.slice(0, 5).join(', ') })}</li>}
                                {plan.eula && run && starts && <li>{t('pack.eula')}</li>}
                            </ul>
                            <ByHand files={review.byhand} />
                            <dl className='market-pack-facts'>
                                <Line name={t('pack.comes')}>
                                    {t('pack.comes_text', { mods: review.mods, count: review.files + review.extras, size: format.size(review.size) })}
                                    {(review.only?.length ?? 0) > 0 && (
                                        <details className='market-list'>
                                            <summary>{t('only.count', { count: review.only!.length })}</summary>
                                            <p className='market-quiet'>{t('only.text')}</p>
                                            {review.only!.map((one) => (
                                                <Choice key={one.sum} on={keep.includes(one.sum)} set={(on) => setKeep(on ? [...keep, one.sum] : keep.filter((sum) => sum !== one.sum))} words={one.name} />
                                            ))}
                                        </details>
                                    )}
                                    {review.skipped > 0 && <Names title={t('pack.skipped', { count: review.skipped })} names={review.skipped_names} />}
                                    {review.contents.length > 0 && <Names title={t('pack.contents', { count: review.contents.length })} names={review.contents.map((one) => one.title)} />}
                                    {review.replaces.length > 0 && <Names title={t('pack.replaces_count', { count: review.replaced })} names={review.replaces} />}
                                </Line>
                                <Line name={t('pack.space')}>{plan.space.free === null ? format.size(plan.space.need) : t('pack.space_has', { need: format.size(plan.space.need), free: format.size(plan.space.free) })}</Line>
                            </dl>
                        </>
                    )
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
                <Button isLoading={go.isPending} disabled={!ready || go.isPending || dropping || other.isPending} onClick={() => go.mutate({ aside, backup: backup && !plan?.no_backup, start: run && starts, theirs, world, unfit, tight, clean, guard: guard && run && starts, keep })}>
                    {t(review.from ? 'update' : 'install')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

function Choice({ on, set, words, tone }: { on: boolean; set: (on: boolean) => void; words: string; tone?: 'bad' }) {
    return (
        <label className='market-pack-check'>
            <Checkbox checked={on} onChange={set} />
            <span>
                {tone && <Dot tone={tone} />} {words}
            </span>
        </label>
    );
}

function Backup({ why, on, set }: { why: NoBackup; on: boolean; set: (on: boolean) => void }) {
    const { t } = useWords();

    return why ? (
        <p className='market-unfit'>
            <Dot tone='busy' /> {t(`pack.backup_${why}`)}
        </p>
    ) : (
        <Choice on={on} set={set} words={t('pack.backup')} />
    );
}

function Line({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div>
            <dt>{name}</dt>
            <dd>{children}</dd>
        </div>
    );
}

function Names({ title, names }: { title: string; names: string[] }) {
    return (
        <details className='market-list'>
            <summary>{title}</summary>
            <ul>
                {names.map((name) => (
                    <li key={name}>
                        <bdi>{name}</bdi>
                    </li>
                ))}
            </ul>
        </details>
    );
}

/** Files whose makers do not let anybody else hand them out: listed with their pages, never worked around. */
export function ByHand({ files }: { files?: { name: string; link: string }[] }) {
    const { t } = useWords();
    if (!files?.length) return null;

    return (
        <div className='market-unfit'>
            <p>
                <Dot tone='busy' /> {t('pack.byhand', { count: files.length })}
            </p>
            <ul className='market-byhand'>
                {files.map((file) => (
                    <li key={file.link + file.name}>
                        <Out href={file.link}>{file.name}</Out>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** The pack that is on the server, above everything that is installed. */
export function PackHere({ pack, start }: { pack: OnServer; start: Start }) {
    const { t } = useWords();
    const format = useFormat();
    const [asking, setAsking] = useState(false);
    const known = start.sources.some((one) => one.id === pack.source && one.types.includes('modpack'));
    const versions = useAsk<{ versions: Version[] }>('/versions', { source: pack.source, type: 'modpack', id: pack.project, fitting: 0 }, { stale: 600_000, enabled: known });
    const here = versions.data?.versions.findIndex((one) => one.number === pack.number) ?? -1;
    // Only what came out after the one that is here; a test version is no reason to update.
    const newer = here > 0 ? versions.data!.versions.slice(0, here).find((one) => one.channel === 'release' && !one.away) : undefined;

    return (
        <div className='market-group'>
            <h3>{t('kinds.modpack')}</h3>
            <ul>
                <li className='market-file'>
                    <Picture src={pack.icon} size={40} />
                    <div className='market-file-words'>
                        <h4 translate='no'>{pack.title}</h4>
                        <p className='market-facts'>
                            <bdi>{pack.number}</bdi>
                            <span>{t('pack.has_files', { count: pack.files })}</span>
                            {pack.since && <span>{format.ago(pack.since)}</span>}
                            {pack.before && <span>{t('pack.was_before', { name: pack.before })}</span>}
                        </p>
                        {newer && (
                            <p className='market-hit-fit'>
                                <Dot tone='busy' /> {t('pack.newer', { version: newer.number })}
                            </p>
                        )}
                    </div>
                    {start.can.packs && (
                        <div className='market-file-acts'>
                            {newer && <Install small one={{ source: pack.source, project: pack.project, version: newer.id, type: 'modpack' }} name={pack.title} words={t('update')} />}
                            <Button size='small' isSecondary onClick={() => setAsking(true)}>
                                {t('remove')}
                            </Button>
                        </div>
                    )}
                </li>
            </ul>
            {asking && <TakeOff start={start} onClose={() => setAsking(false)} />}
        </div>
    );
}

function TakeOff({ start, onClose }: { start: Start; onClose: () => void }) {
    const { t, dir } = useWords();
    const [software, setSoftware] = useState(true);
    const [backup, setBackup] = useState(start.can.backup);
    const [run, setRun] = useState(true);
    const plan = useAsk<Off>('/pack', undefined, { stale: 0, every: (now) => (now?.software?.stops.some((stop) => stop.code === 'reading') ? 2500 : false) });
    const go = useStartChange<{ software: boolean; backup: boolean; start: boolean }>('post', () => '/pack/out', onClose);
    const way = plan.data?.software ?? null;
    const back = !!way && !way.how && software;
    const problems = [...(back ? way.stops.map((one) => one.text) : []), ...(plan.data && (plan.data.rights.length > 0 && (back || plan.data.running)) ? [t('pack.rights', { names: plan.data.rights.join(', ') })] : [])];

    return (
        <Dialog open onClose={onClose} title={t('remove_title', { name: plan.data?.title ?? t('kinds.modpack') })} description={t('out.text')}>
            <div ref={mark} dir={dir} className='market-plan market-pack'>
                {plan.isPending ? (
                    <Waiting rows={3} />
                ) : plan.error ? (
                    <Problem error={plan.error} again={() => void plan.refetch()} />
                ) : (
                    <>
                        {problems.map((text) => (
                            <p key={text} className='market-unfit'>
                                <Dot tone='bad' /> {text}
                            </p>
                        ))}
                        <ul className='market-remarks'>
                            <li>{t('out.files', { count: plan.data.files })}</li>
                            {plan.data.mine.length > 0 && (
                                <li>
                                    <Names title={t('out.mine', { count: plan.data.mine.length })} names={plan.data.mine} />
                                </li>
                            )}
                            {back && <li>{t(way.world === 'restore' ? 'out.world_restore' : way.world === 'fresh' ? 'out.world_fresh' : 'out.world_along')}</li>}
                            {way?.how && <li>{t(`trouble.${way.how}`, { software: way.name })}</li>}
                        </ul>
                        <fieldset className='market-offers'>
                            <legend className='market-hidden'>{t('pack.choices')}</legend>
                            {way && !way.how && <Choice on={software} set={setSoftware} words={t('out.software', { name: way.name })} />}
                            {start.can.backup && <Backup why={plan.data.no_backup} on={backup} set={setBackup} />}
                            <Choice on={run} set={setRun} words={t('out.start')} />
                        </fieldset>
                    </>
                )}
                {go.error && <Problem error={go.error} />}
            </div>
            <Dialog.Footer>
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={go.isPending} disabled={!plan.data || problems.length > 0 || go.isPending} onClick={() => go.mutate({ software: back, backup: backup && !plan.data?.no_backup, start: run })}>
                    {t('remove')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

/** Which mods are in a pack, for one of its versions. */
export function Inside({ source, id, versions }: { source: string; id: string; versions: Version[] }) {
    const { t } = useWords();
    const best = versions.find((one) => one.channel === 'release') ?? versions[0];
    const [version, setVersion] = useState(best?.id ?? '');
    const found = useAsk<{ inside: { title: string; icon: string | null; link: string | null }[] | null; more?: string[] }>('/inside', { source, type: 'modpack', id, version }, { enabled: version !== '', stale: 3_600_000, keep: true });
    if (version === '') return <Nothing title={t('no_versions')} />;

    return (
        <div className='market-inside'>
            <div className='market-pick'>
                <Select value={version} onChange={(value) => setVersion(String(value))} options={versions.map((one) => ({ value: one.id, label: beside(one.number, one.range) }))} />
            </div>
            {found.isPending ? (
                <Waiting rows={6} />
            ) : found.error ? (
                <Problem error={found.error} again={() => void found.refetch()} />
            ) : found.data.inside === null || found.data.inside.length + (found.data.more?.length ?? 0) === 0 ? (
                <p className='market-quiet'>{t('pack.inside_later')}</p>
            ) : (
                <>
                    <p className='market-count'>{t('pack.contents', { count: found.data.inside.length + (found.data.more?.length ?? 0) })}</p>
                    <ul className='market-inside-list'>
                        {found.data.inside.map((one) => (
                            <li key={one.title + one.link}>
                                <Picture src={one.icon} size={28} />
                                {one.link ? <Out href={one.link}>{one.title}</Out> : <span>{one.title}</span>}
                            </li>
                        ))}
                        {found.data.more?.map((name) => (
                            <li key={name}>
                                <Picture src={null} size={28} />
                                <span>{name}</span>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </div>
    );
}
