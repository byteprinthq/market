import { Button, Dialog, NamedIcon, PageHeading, PanelLink, resolvePanelDestination, Select, ServerContentBlock, useCurrentUser, usePanelLocation } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useApi, useAsk, useInstalled, usePlace, useRefresh, useSameServer, useStart, type Setup, type Start, type Updates } from './api';
import Addons from './Addons';
import Browse from './Browse';
import Credit from './Credit';
import Changes from './Changes';
import Crossplay from './Crossplay';
import Installed from './Installed';
import { Nothing, Problem, useTrouble, Waiting } from './parts';
import Project from './Project';
import Running from './Running';
import { mark } from './mark';
import { useWords } from './words';

export default function Page() {
    const { t, silent, dir } = useWords();
    const [place] = usePlace();
    const start = useStart();
    const [choosing, setChoosing] = useState(false);
    const setup = start.data?.setup;

    if (silent) return <ServerContentBlock title=''><Waiting /></ServerContentBlock>;

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='market-page'>
                <PageHeading title={t('title')} description={setup ? <ServerLine setup={setup} onChange={start.data!.can.install ? () => setChoosing(true) : undefined} /> : t('about')} />
                {start.isPending ? (
                    <Waiting />
                ) : start.error ? (
                    <Problem error={start.error} again={() => void start.refetch()} />
                ) : (
                    <>
                        <Tabs start={start.data} />
                        <Running start={start.data} />
                        {place.tab === 'changes' ? (
                            <Changes running={start.data.change} />
                        ) : !setup!.software ? (
                            <Nothing title={t('setup.unknown')} text={t('setup.unknown_text')}>
                                {start.data.can.install && <Button onClick={() => setChoosing(true)}>{t('setup.choose')}</Button>}
                            </Nothing>
                        ) : setup!.software === 'bedrock' ? (
                            <Addons />
                        ) : place.tab === 'crossplay' && start.data.crossplay ? (
                            <Crossplay />
                        ) : place.tab === 'installed' ? (
                            <Installed start={start.data} />
                        ) : start.data.sources.length === 0 ? (
                            start.data.barred.kinds.length + start.data.barred.sources.length > 0 ? (
                                <Nothing title={t('closed_all_title')} text={t('closed_all')} />
                            ) : (
                                <Nothing title={t('no_sources')} text={t('no_sources_text')} />
                            )
                        ) : place.project ? (
                            <Project start={start.data} />
                        ) : (
                            <Browse start={start.data} />
                        )}
                        {choosing && <Choose start={start.data} onClose={() => setChoosing(false)} />}
                    </>
                )}
            </div>
            <Credit />
        </ServerContentBlock>
    );
}

function ServerLine({ setup, onChange }: { setup: Setup; onChange?: () => void }) {
    const { t } = useWords();
    const name = [setup.label || t('setup.none'), setup.game].filter(Boolean).join(' ');

    return (
        <span className='market-server'>
            <span>{setup.software ? t('setup.for', { name }) : t('about')}</span>
            {setup.software && <span className='market-server-why'>{setup.chosen ? t('setup.why.chosen') : setup.why[0] ? t(`setup.why.${setup.why[0]}`) : ''}</span>}
            {onChange && setup.software && (
                <button type='button' className='market-link' onClick={onChange}>
                    {t('setup.change')}
                </button>
            )}
        </span>
    );
}

function Tabs({ start }: { start: Start }) {
    const { t } = useWords();
    const [place] = usePlace();
    const { params } = usePanelLocation();
    const here = useInstalled();
    useSameServer(here.data, here.dataUpdatedAt);
    const updates = useAsk<Updates>('/updates', undefined, { stale: 600_000, enabled: start.setup.software !== 'bedrock' && here.data !== undefined && here.data.unread === 0 && here.data.files.length > 0 });
    const waiting = Object.keys(updates.data?.updates ?? {}).length;
    const last = { id: 'changes' as const, name: t('tabs.changes') };
    // There is no list to look through for a Bedrock server: its packs come from the person.
    const tabs: { id: 'installed' | 'crossplay' | 'changes' | undefined; name: string; count?: number; news?: number }[] =
        start.setup.software === 'bedrock'
            ? [{ id: undefined, name: t('tabs.addons') }, last]
            : [
                  { id: undefined, name: t('tabs.browse') },
                  { id: 'installed' as const, name: t('tabs.installed'), count: here.data?.files.length, news: waiting },
                  ...(start.crossplay ? [{ id: 'crossplay' as const, name: t('tabs.crossplay') }] : []),
                  last,
              ];

    return (
        <nav className='market-tabs' aria-label={t('title')}>
            {tabs.map((tab) => (
                <PanelLink key={tab.id || 'browse'} className='market-tab' data-on={place.tab === tab.id} aria-current={place.tab === tab.id ? 'page' : undefined} destination={{ extension: 'market', screen: 'main', params: { id: params.id ?? '' }, search: tab.id ? { tab: tab.id } : {} }}>
                    {tab.name}
                    {!!tab.count && <span className='market-tab-count'>{tab.count}</span>}
                    {!!tab.news && (
                        <span className='market-tab-news' title={t('updates_there', { count: tab.news })}>
                            <span className='market-dot' data-tone='busy' />
                            <span className='market-hidden'>{t('updates_there', { count: tab.news })}</span>
                        </span>
                    )}
                </PanelLink>
            ))}
        </nav>
    );
}

/** Another extension of ours changes the software of a server. Only a link, and only when it is there. */
export function VersionsLink() {
    const { t } = useWords();
    const { params } = usePanelLocation();
    const destination = { extension: 'versions', screen: 'main', params: { id: params.id ?? '' } };
    try {
        resolvePanelDestination(destination);
    } catch {
        return null;
    }

    return (
        <PanelLink className='market-link' destination={destination}>
            {t('pack.versions')}
        </PanelLink>
    );
}

/** Where the owner of the panel allows a software, or finds an egg for it, for the one person who can. */
export function EggsLink({ none }: { none: boolean }) {
    const { t } = useWords();

    return useCurrentUser().rootAdmin ? (
        <PanelLink className='market-link' destination={{ to: none ? '/panel/eggs/catalog' : '/panel/eggs' }}>
            {t('pack.eggs')}
        </PanelLink>
    ) : null;
}

function Choose({ start, onClose }: { start: Start; onClose: () => void }) {
    const { t, dir } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const refresh = useRefresh();
    const words = useTrouble();
    const [software, setSoftware] = useState(start.setup.software ?? 'paper');
    const [game, setGame] = useState(start.setup.game ?? '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<unknown>(null);
    const games = useAsk<{ games: string[] }>('/games', undefined, { stale: 3_600_000 });
    const java = !['rust', 'valheim', 'velocity', 'waterfall', 'bungeecord', 'bedrock'].includes(software);
    const save = async (value: { software: string | null; game: string | null }) => {
        setBusy(true);
        setError(null);
        try {
            await api.send('put', '/setup', value);
            await client.invalidateQueries({ queryKey: ['market', api.uuid, '/'] });
            refresh();
            onClose();
        } catch (cause) {
            setError(cause);
            setBusy(false);
        }
    };
    useEffect(() => {
        if (java && !game && games.data?.games[0]) setGame(games.data.games[0]);
    }, [java, game, games.data]);

    return (
        <Dialog open onClose={onClose} title={t('setup.title')} description={t('setup.text')}>
            <div ref={mark} dir={dir} className='market-form'>
                <label htmlFor='market-software'>{t('setup.software')}</label>
                <Select id='market-software' value={software} onChange={(value) => setSoftware(String(value))} options={Object.entries(start.software).map(([value, label]) => ({ value, label }))} />
                {java && (
                    <>
                        <label htmlFor='market-game'>{t('setup.game')}</label>
                        <Select id='market-game' value={game} onChange={(value) => setGame(String(value))} options={[...new Set([...(game ? [game] : []), ...(games.data?.games ?? [])])].map((value) => ({ value, label: value }))} />
                    </>
                )}
                {error !== null && (
                    <p className='market-error' role='alert'>
                        {words(error)}
                    </p>
                )}
            </div>
            <Dialog.Footer>
                {start.setup.chosen && (
                    <Button isSecondary disabled={busy} onClick={() => void save({ software: null, game: null })}>
                        {t('setup.auto')}
                    </Button>
                )}
                <Button isLoading={busy} disabled={busy} onClick={() => void save({ software, game: java && game ? game : null })}>
                    {t('save')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

export function Back({ onClick, children }: { onClick: () => void; children: string }) {
    return (
        <button type='button' className='market-back' onClick={onClick}>
            <NamedIcon name='chevron-left' size={16} aria-hidden />
            {children}
        </button>
    );
}
