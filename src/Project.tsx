import { Button, NamedIcon, Switch } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useAsk, usePlace, type Need, type Project as About, type Rich, type Start, type Version } from './api';
import { Channel, choice, Kinds, tagName } from './Browse';
import { Inside } from './Pack';
import { Back } from './Page';
import { Collect } from './basket';
import { Install, PlanDialog } from './Plan';
import { Dot, Nothing, Out, Picture, Problem, Segments, Shot, Text, useFormat, Waiting } from './parts';
import { useWords } from './words';

export default function Project({ start }: { start: Start }) {
    const { t } = useWords();
    const format = useFormat();
    const [place, go] = usePlace();
    const { type, source } = choice(start, place);
    const from = { source, type, id: place.project };
    const [view, setView] = useState<'about' | 'versions' | 'inside'>('about');
    const [to, setTo] = useState<string | null>(null);
    const pack = type === 'modpack';
    const about = useAsk<About>('/project', from, { stale: 600_000 });
    const fitting = useAsk<{ versions: Version[] }>('/versions', { ...from, fitting: pack ? 0 : 1 }, { stale: 300_000 });
    const best = fitting.data?.versions.find((one) => one.channel === 'release') ?? fitting.data?.versions[0];
    const may = pack ? start.can.packs : start.can.install && start.setup.loads.includes(type);
    const over = !!best?.size && tooLarge(start.up_to, best.size);
    const back = <Back onClick={() => go({ ...place, project: undefined })}>{t('back')}</Back>;

    if (about.isPending) {
        return (
            <section className='market-project'>
                {back}
                <Waiting rows={4} tall />
            </section>
        );
    }
    if (about.error) {
        return (
            <section className='market-project'>
                {back}
                <Problem error={about.error} again={() => void about.refetch()} />
            </section>
        );
    }
    const one = about.data;
    const name = start.sources.find((from) => from.id === source)?.name ?? source;

    return (
        <section className='market-project'>
            {back}
            <header className='market-project-head'>
                <Picture src={one.icon} size={72} />
                <div className='market-project-title'>
                    <h2 translate='no'>{one.title}</h2>
                    <p translate='no'>{one.text}</p>
                </div>
                <div className='market-project-act'>
                    {one.here !== null && (
                        <span className='market-here'>
                            <Dot tone='good' /> {t('installed_version', { version: one.here })}
                        </span>
                    )}
                    {may && best && !best.away && best.number !== one.here && <Install one={{ source, project: one.id, type }} name={one.title} words={one.here === null ? undefined : t('update')} disabled={over} />}
                    {may && best && !best.away && one.here === null && <Collect one={{ source, project: one.id, type }} name={one.title} />}
                    {may && over && <span className='market-over'>{t('over_size', { mb: start.up_to })}</span>}
                    {best?.away && <Out href={best.away}>{t('get_there')}</Out>}
                </div>
            </header>
            <Kinds start={start} type={type} />
            {one.players && (
                <p className='market-hint'>
                    <Dot tone='busy' /> {t('only.title')}. {t('only.text')}
                </p>
            )}
            {type === 'mod' && !start.setup.loads.includes('mod') && start.setup.game && start.can.packs && one.here === null && ['fabric', 'quilt', 'forge', 'neoforge'].some((loader) => one.loaders?.includes(loader)) && (
                <div className='market-bar'>
                    <p>{t('move.offer')}</p>
                    <div className='market-bar-acts'>
                        {['fabric', 'quilt', 'forge', 'neoforge']
                            .filter((loader) => one.loaders?.includes(loader))
                            .map((loader) => (
                                <Button key={loader} size='small' isSecondary onClick={() => setTo(loader)}>
                                    {t('move.with', { software: start.software[loader] ?? loader })}
                                </Button>
                            ))}
                    </div>
                    {to && <PlanDialog wanted={[{ source, project: one.id, type }]} to={to} onClose={() => setTo(null)} />}
                </div>
            )}
            {start.setup.loads.includes(type) && !pack && fitting.data && fitting.data.versions.length === 0 && (
                <p className='market-hit-fit'>
                    <Dot tone='busy' /> {t('nothing_fits', { name: [start.setup.label, start.setup.game].filter(Boolean).join(' ') })}
                </p>
            )}
            <div className='market-project-body'>
                <div className='market-project-main'>
                    <Segments label={one.title} value={view} options={[{ value: 'about', label: t('about_it') }, { value: 'versions', label: t('versions') }, ...(pack ? [{ value: 'inside' as const, label: t('pack.inside') }] : [])]} onChange={setView} />
                    {view === 'inside' ? (
                        fitting.data ? <Inside source={source} id={one.id} versions={fitting.data.versions} /> : <Waiting rows={6} />
                    ) : view === 'versions' ? (
                        <Versions from={from} may={may} title={one.title} here={one.here} upTo={start.up_to} />
                    ) : (
                        <>
                            {one.gallery.length > 0 && (
                                <ul className='market-gallery' aria-label={t('pictures')}>
                                    {one.gallery.map((shot) => (
                                        <li key={shot.src}>
                                            <Shot src={shot.src} alt={shot.title} />
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {one.body.length > 0 ? <Text of={one.body} /> : <p className='market-quiet'>{t('no_text')}</p>}
                        </>
                    )}
                </div>
                <aside className='market-project-facts' aria-label={t('facts')}>
                    <dl>
                        {one.author && <Fact name={t('author')}>{one.author}</Fact>}
                        <Fact name={t('downloads')}>{format.count(one.downloads)}</Fact>
                        {one.updated && (
                            <Fact name={t('updated')}>
                                <bdi>{format.day(one.updated)}</bdi>
                            </Fact>
                        )}
                        {one.range && (
                            <Fact name={t('made_for')}>
                                <bdi>{one.range}</bdi>
                            </Fact>
                        )}
                        <Fact name={t('licence')}>{one.licence.name ? one.licence.link ? <Out href={one.licence.link}>{one.licence.name}</Out> : one.licence.name : t('licence_unknown')}</Fact>
                        {one.tags.length > 0 && <Fact name={t('subjects')}>{one.tags.map(tagName).join(', ')}</Fact>}
                    </dl>
                    <ul className='market-links'>
                        {one.link && (
                            <li>
                                <Out href={one.link}>{t('on_source', { name })}</Out>
                            </li>
                        )}
                        {Object.entries(one.links).map(([kind, href]) => (
                            <li key={kind}>
                                <Out href={href}>{t(`links.${kind}`)}</Out>
                            </li>
                        ))}
                    </ul>
                </aside>
            </div>
        </section>
    );
}

function Fact({ name, children }: { name: string; children: React.ReactNode }) {
    return (
        <div>
            <dt>{name}</dt>
            <dd>{children}</dd>
        </div>
    );
}

/** `mb` is the largest file the plan allows; 0 is no limit of the plan. */
const tooLarge = (mb: number, size: number) => mb > 0 && size > mb * 1048576;

function Versions({ from, may, title, here, upTo }: { from: { source: string; type: Start['setup']['types'][number]; id?: string }; may: boolean; title: string; here: string | null; upTo: number }) {
    const { t } = useWords();
    const pack = from.type === 'modpack';
    const [all, setAll] = useState(pack);
    const [tests, setTests] = useState(false);
    const found = useAsk<{ versions: Version[]; more: boolean }>('/versions', { ...from, fitting: all ? 0 : 1 }, { stale: 300_000, keep: true });
    const early = found.data?.versions.filter((one) => one.channel !== 'release').length ?? 0;
    // Where there never was anything else, hiding them would leave nothing.
    const hidden = early < (found.data?.versions.length ?? 0) ? early : 0;
    const shown = (found.data?.versions ?? []).filter((one) => tests || hidden === 0 || one.channel === 'release' || one.number === here);

    return (
        <div className='market-versions'>
            <div className='market-versions-bar'>
                {!pack && !['umod', 'spiget', 'thunderstore'].includes(from.source) && <Switch checked={!all} onChange={(on) => setAll(!on)} label={t('only_fitting')} />}
                {hidden > 0 && <Switch checked={tests} onChange={setTests} label={t('test_versions', { count: hidden })} />}
            </div>
            {found.isPending ? (
                <Waiting rows={5} />
            ) : found.error ? (
                <Problem error={found.error} again={() => void found.refetch()} />
            ) : found.data.versions.length === 0 ? (
                <Nothing title={t('no_versions')} text={t('no_versions_text')} />
            ) : (
                <ul data-old={found.isPlaceholderData}>
                    {shown.map((version) => (
                        <Row key={version.id} version={version} from={from} may={may} title={title} here={here} upTo={upTo} />
                    ))}
                </ul>
            )}
            {found.data?.more && <p className='market-quiet'>{t('newest_only')}</p>}
        </div>
    );
}

function Row({ version, from, may, title, here, upTo }: { version: Version; from: { source: string; type: Start['setup']['types'][number]; id?: string }; may: boolean; title: string; here: string | null; upTo: number }) {
    const pack = from.type === 'modpack';
    const { t } = useWords();
    const format = useFormat();
    const [open, setOpen] = useState(false);
    const more = useAsk<Version & { changes: Rich[]; needs: Need[] }>('/version', { ...from, version: version.id }, { enabled: open, stale: 3_600_000 });

    return (
        <li className='market-version'>
            <div className='market-version-row'>
                <button type='button' className='market-version-open' aria-expanded={open} onClick={() => setOpen(!open)}>
                    <NamedIcon name='chevron-right' size={16} aria-hidden />
                    <span>
                        <strong>
                            <bdi>{version.number}</bdi>
                        </strong>{' '}
                        <Channel channel={version.channel} />
                        <span className='market-facts'>
                            <bdi>{format.day(version.date)}</bdi>
                            {version.range && (
                                <span>
                                    <bdi>{version.range}</bdi>
                                </span>
                            )}
                            {version.loaders.length > 0 && <span>{version.loaders.map(tagName).join(', ')}</span>}
                            {!!version.size && <span>{format.size(version.size)}</span>}
                        </span>
                        {!!version.size && tooLarge(upTo, version.size) && (
                            <span className='market-hit-fit market-over'>
                                <Dot tone='busy' /> {t('over_size', { mb: upTo })}
                            </span>
                        )}
                        {!pack && (version.fits === 'version' || version.fits === 'software') && (
                            <span className='market-hit-fit'>
                                <Dot tone='busy' /> {t(`fits.${version.fits}`)}
                            </span>
                        )}
                    </span>
                </button>
                {here === version.number ? (
                    <span className='market-here'>
                        <Dot tone='good' /> {t('installed')}
                    </span>
                ) : version.away ? (
                    <Out href={version.away}>{t('to_page')}</Out>
                ) : (
                    may && (pack || version.fits !== 'software') && <Install small one={{ source: from.source, project: from.id!, version: version.id, type: from.type }} name={`${title} ${version.number}`} disabled={!!version.size && tooLarge(upTo, version.size)} />
                )}
            </div>
            {open && (
                <div className='market-version-more'>
                    {more.isPending ? (
                        <Waiting rows={2} />
                    ) : more.error ? (
                        <Problem error={more.error} />
                    ) : (
                        <>
                            {more.data.needs.length > 0 && (
                                <ul className='market-needs'>
                                    {more.data.needs.map((need, at) => (
                                        <li key={at}>
                                            {t(`needs.${need.kind}`)} <strong>{need.name}</strong> {need.link && <Out href={need.link}>{t('to_page')}</Out>}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {more.data.changes.length > 0 ? <Text of={more.data.changes} /> : <p className='market-quiet'>{t('no_changes_text')}</p>}
                        </>
                    )}
                </div>
            )}
        </li>
    );
}
