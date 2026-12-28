import { Button, Checkbox, Dialog, Input, NamedIcon, PanelLink, Switch, usePanelLocation } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { useApi, useAsk, useInstalled, usePlace, useStartChange, type HereFile, type Kind, type Start, type Updates, type Wanted } from './api';
import { Dot, Nothing, Out, Picture, Problem, useFormat, useTrouble, Waiting } from './parts';
import { PackHere } from './Pack';
import { PlanDialog } from './Plan';
import { Several } from './Several';
import { MergeDialog } from './Merged';
import { mark } from './mark';
import { useWords } from './words';

const nameOf = (file: HereFile) => file.origin?.title || file.about?.name || file.name.replace(/\.disabled$/, '');

export default function Installed({ start }: { start: Start }) {
    const { t } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const here = useInstalled();
    const unread = here.data?.unread ?? 0;
    const tidy = here.data?.tidy ?? false;
    const [, go] = usePlace();
    const updates = useAsk<Updates>('/updates', undefined, { stale: 600_000, enabled: here.data !== undefined && unread === 0 && here.data.files.length > 0 });
    const [reading, setReading] = useState<unknown>(null);
    const [wanted, setWanted] = useState<Wanted[] | null>(null);
    const [into, setInto] = useState<string | undefined>();
    // Data packs in another world than the one the server plays.
    const elsewhere = (file: HereFile) => (file.type === 'datapack' && !file.path.startsWith(`${start.setup.world}/`) ? file.path.slice(0, file.path.indexOf('/datapacks/')) : undefined);
    const [filter, setFilter] = useState('');
    const [again, setAgain] = useState(false);
    /** The marked files; null: nothing is being marked. */
    const [marked, setMarked] = useState<string[] | null>(null);
    const asked = useRef(false);

    // Files nobody has read yet are read bit by bit, and the list fills itself.
    useEffect(() => {
        if (!tidy || asked.current || reading) return;
        asked.current = true;
        api.send('post', '/identify')
            .then(() => client.invalidateQueries({ queryKey: ['market', api.uuid, '/installed'] }))
            .catch(setReading)
            .finally(() => (asked.current = false));
    }, [tidy, here.dataUpdatedAt, reading]);

    if (here.isPending) return <Waiting rows={6} />;
    if (here.error) return <Problem error={here.error} again={() => void here.refetch()} />;

    const found = updates.data?.updates ?? {};
    const files = here.data.files;
    const shown = files.filter((file) => `${nameOf(file)} ${file.name}`.toLowerCase().includes(filter.trim().toLowerCase()));
    const want = (file: HereFile): Wanted => ({ source: file.origin!.source, project: file.origin!.project, version: found[file.path].id, type: file.type });
    const ready = files.filter((file) => found[file.path] && file.origin && !file.off && !elsewhere(file));
    const chosen = files.filter((file) => marked?.includes(file.path));
    // Only what a source still knows can be fetched once more.
    const whole = (file: HereFile) => file.origin !== null && !!file.origin.version && !file.off && !elsewhere(file);
    const begin = (list: Wanted[]) => {
        setInto(undefined);
        setWanted(list.slice(0, 30));
    };
    const check = async () => {
        setAgain(true);
        try {
            client.setQueryData(['market', api.uuid, '/updates', null], await api.get('/updates', { again: 1 }));
        } catch {
            void updates.refetch();
        }
        setAgain(false);
    };

    return (
        <section className='market-installed'>
            {files.length > 0 && (
                <div className='market-bar'>
                    <p role='status'>
                        {unread > 0 && !tidy ? t('not_read', { count: unread }) : unread > 0 && !reading ? t('reading', { count: unread }) : updates.isFetching || again ? t('checking') : ready.length > 0 ? t('updates_there', { count: ready.length }) : updates.error || reading ? t('not_checked') : t('all_new')}
                    </p>
                    <div className='market-bar-acts'>
                        {files.length > 8 && <Input type='search' value={filter} onChange={(event) => setFilter(event.currentTarget.value)} placeholder={t('filter')} aria-label={t('filter')} />}
                        {(start.can.install || start.can.manage || start.can.packs) && (
                            <Button isSecondary size='small' disabled={again || unread > 0} onClick={() => (reading ? setReading(null) : void check())}>
                                {t('check_again')}
                            </Button>
                        )}
                        {(start.can.install || start.can.manage) && files.length > 1 && marked === null && (
                            <Button isSecondary size='small' disabled={unread > 0} onClick={() => setMarked([])}>
                                {t('several.begin')}
                            </Button>
                        )}
                        {start.can.install && ready.length > 0 && marked === null && (
                            <Button size='small' onClick={() => {
                                    setInto(undefined);
                                    setWanted(ready.slice(0, 30).map(want));
                                }}>
                                {t('update_all')}
                            </Button>
                        )}
                    </div>
                </div>
            )}
            {marked !== null && (
                <Several
                    files={chosen}
                    all={shown.length}
                    may={start.can}
                    names={nameOf}
                    onUpdate={start.can.install && chosen.some((file) => ready.includes(file)) ? () => begin(chosen.filter((file) => ready.includes(file)).map(want)) : undefined}
                    onAgain={start.can.install && chosen.some(whole) ? () => begin(chosen.filter(whole).map((file) => ({ source: file.origin!.source, project: file.origin!.project, version: file.origin!.version, type: file.type, again: true }))) : undefined}
                    onAll={() => setMarked(shown.map((file) => file.path))}
                    onDone={() => setMarked(null)}
                />
            )}
            {reading !== null && <Problem error={reading} again={() => setReading(null)} />}
            {files.length === 0 && !here.data.resourcepack && !here.data.pack ? (
                <Nothing title={t('empty')} text={start.sources.length === 0 && start.barred.kinds.length + start.barred.sources.length > 0 ? t('closed_all') : t('empty_text', { folder: start.setup.folder ?? 'datapacks' })}>
                    <Button disabled={start.sources.length === 0} onClick={() => go({})}>
                        {t('look_around')}
                    </Button>
                </Nothing>
            ) : (
                <>
                    {here.data.pack && <PackHere pack={here.data.pack} start={start} />}
                    {(['plugin', 'mod', 'datapack'] as Kind[]).map((type) => {
                        const some = shown.filter((file) => file.type === type).sort((a, b) => Number(!!found[b.path]) - Number(!!found[a.path]) || nameOf(a).localeCompare(nameOf(b)));
                        return some.length === 0 ? null : (
                            <div key={type} className='market-group'>
                                {(new Set(files.map((file) => file.type)).size > 1 || here.data.resourcepack) && <h3>{t(`kinds.${type}`)}</h3>}
                                <ul>
                                    {some.map((file) => (
                                        <Row key={file.path} marked={marked === null ? undefined : marked.includes(file.path)} onMark={(on) => setMarked((list) => (on ? [...(list ?? []), file.path] : (list ?? []).filter((path) => path !== file.path)))} file={file} update={found[file.path]?.number} may={start.can} world={elsewhere(file)} onUpdate={() => {
                                            setInto(elsewhere(file));
                                            setWanted([want(file)]);
                                        }} />
                                    ))}
                                </ul>
                            </div>
                        );
                    })}
                    {shown.length === 0 && files.length > 0 && <Nothing title={t('none')} />}
                    {here.data.resourcepack && <Pack pack={here.data.resourcepack} may={start.can.manage} change={start.can.install} />}
                </>
            )}
            {wanted && <PlanDialog wanted={wanted} into={into} onClose={() => setWanted(null)} onStarted={() => setMarked(null)} />}
        </section>
    );
}

function Row({ file, world, update, may, marked, onMark, onUpdate }: { marked?: boolean; onMark: (on: boolean) => void; file: HereFile; world?: string; update?: string; may: Start['can']; onUpdate: () => void }) {
    const { t, dir } = useWords();
    const format = useFormat();
    const { params } = usePanelLocation();
    const trouble = useTrouble();
    const [whole, setWhole] = useState(false);
    const [asking, setAsking] = useState(false);
    const turn = useStartChange<{ path: string; on: boolean }>('post', () => '/switch');
    const remove = useStartChange<{ paths: string[]; settings?: boolean }>('post', () => '/remove', () => setAsking(false));
    const name = nameOf(file);
    const number = file.origin?.number || file.about?.version;

    return (
        <li className='market-file' data-off={file.off} data-marking={marked !== undefined}>
            {marked !== undefined && (
                <span className='market-mark'>
                    <Checkbox checked={marked} onChange={onMark} aria-label={t('several.mark', { name })} />
                </span>
            )}
            <Picture src={file.origin?.icon ?? null} size={40} />
            <div className='market-file-words'>
                <h4 translate='no'>
                    {file.origin ? (
                        <PanelLink destination={{ extension: 'market', screen: 'main', params: { id: params.id ?? '' }, search: { source: file.origin.source, type: file.type, project: file.origin.project } }}>{name}</PanelLink>
                    ) : (
                        name
                    )}
                    {number && <bdi className='market-number'>{number}</bdi>}
                    {file.off && !may.manage && <span className='market-off'>{t('off')}</span>}
                </h4>
                <p className='market-facts'>
                    {world && <bdi>{world}</bdi>}
                    <bdi className='market-file-name'>{file.name}</bdi>
                    {file.size !== null && <span>{format.size(file.size)}</span>}
                    {!file.read ? <span>{t('unread')}</span> : !file.origin && !file.folder && <span>{t('unknown')}</span>}
                </p>
                {(turn.error || remove.error) && (
                    <p className='market-error' role='alert'>
                        {trouble(turn.error ?? remove.error)}
                    </p>
                )}
            </div>
            <div className='market-file-acts'>
                {update && !file.off && (
                    <>
                        <span className='market-new'>
                            <Dot tone='busy' /> <bdi>{update}</bdi>
                        </span>
                        {may.install && (
                            <Button size='small' aria-label={`${t('update')}: ${name}`} onClick={onUpdate}>
                                {t('update')}
                            </Button>
                        )}
                    </>
                )}
                {may.manage && !file.folder && (
                    <span className='market-switch'>
                        <span aria-hidden>{t((turn.isPending ? file.off : !file.off) ? 'on' : 'off')}</span>
                        <Switch checked={turn.isPending ? file.off : !file.off} disabled={turn.isPending} onChange={(on) => turn.mutate({ path: file.path, on })} aria-label={t('use', { name })} />
                    </span>
                )}
                {may.manage && (
                    <button type='button' className='market-icon-button' aria-label={t('remove_name', { name })} title={t('remove')} onClick={() => setAsking(true)}>
                        <NamedIcon name='trash-2' size={17} aria-hidden />
                    </button>
                )}
            </div>
            <Dialog.Confirm open={asking} onClose={() => setAsking(false)} title={t('remove_title', { name })} confirm={t('remove')} pending={remove.isPending} onConfirmed={() => remove.mutate({ paths: [file.path], settings: whole })}>
                <span ref={mark} dir={dir} className='market-ask'>{t(whole ? 'remove_whole' : 'remove_text')}</span>
                {file.settings && (
                    <label className='market-pack-check'>
                        <Checkbox checked={whole} onChange={setWhole} />
                        <span>{t('remove_settings', { folder: file.settings })}</span>
                    </label>
                )}
            </Dialog.Confirm>
        </li>
    );
}

function Pack({ pack, may, change }: { pack: { title: string; url: string }; may: boolean; change: boolean }) {
    const { t } = useWords();
    const trouble = useTrouble();
    const remove = useStartChange<{ resourcepack: boolean }>('post', () => '/remove');
    const [open, setOpen] = useState(false);

    return (
        <div className='market-group'>
            <h3>{t('kinds.resourcepack')}</h3>
            <ul>
                <li className='market-file'>
                    <Picture src={null} size={40} />
                    <div className='market-file-words'>
                        <h4>{pack.title}</h4>
                        <p className='market-facts'>
                            <span>{t('resourcepack_text')}</span>
                            {pack.url && <Out href={pack.url}>{t('file')}</Out>}
                        </p>
                        {remove.error && (
                            <p className='market-error' role='alert'>
                                {trouble(remove.error)}
                            </p>
                        )}
                    </div>
                    {(may || change) && (
                        <div className='market-file-acts'>
                            {change && (
                                <Button size='small' isSecondary onClick={() => setOpen(true)}>
                                    {t('merge.open')}
                                </Button>
                            )}
                            {may && (
                                <button type='button' className='market-icon-button' disabled={remove.isPending} aria-label={t('remove_name', { name: pack.title })} title={t('remove')} onClick={() => remove.mutate({ resourcepack: true })}>
                                    <NamedIcon name='trash-2' size={17} aria-hidden />
                                </button>
                            )}
                        </div>
                    )}
                </li>
            </ul>
            {open && <MergeDialog onClose={() => setOpen(false)} />}
        </div>
    );
}
