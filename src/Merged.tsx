import { Button, Dialog, NamedIcon } from '@pterodactyl/sdk';
import { useEffect, useState } from 'react';
import { useAsk, useStartChange } from './api';
import { mark } from './mark';
import { Dot, Problem, useFormat, useTrouble, Waiting } from './parts';
import { useWords } from './words';

export interface Layer {
    source: string;
    project: string;
    version?: string | null;
    title: string;
    number?: string;
}
interface Now {
    packs: Layer[];
    url: string | null;
    sha1: string | null;
    size: number | null;
    may: boolean;
    most: number;
    inside: boolean;
}
const MOST = 10;

/** The resource packs of a server in their order: the panel makes one of them, because a server can only name one. */
export function MergeDialog({ more = [], onClose, onStarted }: { more?: Layer[]; onClose: () => void; onStarted?: () => void }) {
    const { t, dir } = useWords();
    const format = useFormat();
    const trouble = useTrouble();
    const now = useAsk<Now>('/merged', undefined, { stale: 0 });
    const [list, setList] = useState<Layer[] | null>(null);
    const go = useStartChange<{ packs: { source: string; project: string; version?: string | null }[] }>('post', () => '/merged', () => {
        onStarted?.();
        onClose();
    });
    // New ones come on top of those that are there.
    useEffect(() => {
        if (now.data && list === null) setList([...more, ...now.data.packs.filter((one) => !more.some((other) => other.project === one.project && other.source === one.source))]);
    }, [now.data]);
    const move = (at: number, by: number) => {
        const next = [...list!];
        const [one] = next.splice(at, 1);
        next.splice(at + by, 0, one);
        setList(next);
    };

    return (
        <Dialog open onClose={onClose} title={t('merge.title')} description={t('merge.text')}>
            <div ref={mark} dir={dir} className='market-plan'>
                {now.isPending || (!now.error && list === null) ? (
                    <Waiting rows={3} />
                ) : now.error ? (
                    <Problem error={now.error} again={() => void now.refetch()} />
                ) : (
                    <>
                        <ol className='market-layers'>
                            {list!.map((one, at) => (
                                <li key={`${one.source}:${one.project}`}>
                                    <span className='market-layer-name'>
                                        <strong>{one.title}</strong>
                                        {one.number && <bdi className='market-quiet'>{one.number}</bdi>}
                                    </span>
                                    <button type='button' className='market-icon-button' disabled={at === 0} aria-label={t('merge.up', { name: one.title })} title={t('merge.up', { name: one.title })} onClick={() => move(at, -1)}>
                                        <NamedIcon name='chevron-up' size={17} aria-hidden />
                                    </button>
                                    <button type='button' className='market-icon-button' disabled={at === list!.length - 1} aria-label={t('merge.down', { name: one.title })} title={t('merge.down', { name: one.title })} onClick={() => move(at, 1)}>
                                        <NamedIcon name='chevron-down' size={17} aria-hidden />
                                    </button>
                                    <button type='button' className='market-icon-button' aria-label={t('remove_name', { name: one.title })} title={t('remove')} onClick={() => setList(list!.filter((other) => other !== one))}>
                                        <NamedIcon name='trash-2' size={17} aria-hidden />
                                    </button>
                                </li>
                            ))}
                        </ol>
                        {list!.length < MOST && (
                            <p className='market-quiet'>{t('merge.more')}</p>
                        )}
                        <ul className='market-remarks'>
                            <li>{t('merge.how', { mb: now.data!.most })}</li>
                            {now.data!.size !== null && <li>{t('merge.now', { size: format.size(now.data!.size) })}</li>}
                            {now.data!.inside && (
                                <li>
                                    <Dot tone='busy' /> {t('merge.inside')}
                                </li>
                            )}
                        </ul>
                        {go.error && (
                            <p className='market-error' role='alert'>
                                {trouble(go.error)}
                            </p>
                        )}
                    </>
                )}
            </div>
            <Dialog.Footer>
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={go.isPending} disabled={go.isPending || !list?.length || list.length > MOST || !now.data?.may} onClick={() => go.mutate({ packs: list!.map(({ source, project, version }) => ({ source, project, version })) })}>
                    {t('merge.go')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
