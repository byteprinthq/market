import { Button, Checkbox, Dialog, ProgressBar, useSendServerPower, useServerPermission } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { deed, isBusy, useApi, useAsk, useRefresh, useStartChange, type Change, type Installed, type Start } from './api';
import { counted, Dot, Problem, useFormat, useTrouble } from './parts';
import { VersionsLink } from './Page';
import { useWords } from './words';

/** What Market is doing right now, on every tab, also after the page was closed and opened again. */
export default function Running({ start }: { start: Start }) {
    const { t } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const refresh = useRefresh();
    const mark = ['market', api.uuid, 'current'];
    const current = useAskCurrent(start.change);
    const change = useAsk<Change>(`/changes/${current}`, undefined, { enabled: !!current, stale: 0, every: (data) => (!data || isBusy(data) ? 1200 : false) });
    const here = useAsk<Installed>('/installed', undefined, { stale: 20_000 });
    const status = change.data?.status;
    const before = useRef(status);

    useEffect(() => {
        if (before.current !== status && status && !['reading', 'waiting', 'running', 'undoing'].includes(status)) refresh();
        before.current = status;
    }, [status, refresh]);

    if (current && change.data) return <Bar change={change.data} start={start} restart={here.data?.restart ?? false} onClose={() => client.setQueryData(mark, '')} />;

    return here.data?.restart ? (
        <div className='market-now'>
            <p className='market-now-title'>
                <Dot tone='busy' /> {t('restart_needed')}
            </p>
            <Restart />
        </div>
    ) : null;
}

/** The change this page started last, or the one the server says is under way. '' when it was closed. */
function useAskCurrent(running: string | null): string {
    const { uuid } = useApi();
    const client = useQueryClient();
    const [, again] = useState(0);
    useEffect(
        () =>
            client.getQueryCache().subscribe((event) => {
                if (event.query.queryKey[2] === 'current' && event.query.queryKey[1] === uuid && event.type === 'updated') again((count) => count + 1);
            }),
        [client, uuid]
    );

    return client.getQueryData<string>(['market', uuid, 'current']) ?? running ?? '';
}

function Restart() {
    const { t } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const may = useServerPermission('control.restart');
    const power = useSendServerPower(api.uuid);
    const trouble = useTrouble();
    const [sent, setSent] = useState(false);
    const [asking, setAsking] = useState(false);
    if (!may) return null;

    return (
        <>
            <Button size='small' isSecondary disabled={sent} onClick={() => setAsking(true)}>
                {sent ? t('restarting') : t('restart')}
            </Button>
            <Dialog.Confirm
                open={asking}
                onClose={() => setAsking(false)}
                title={t('restart_title')}
                confirm={t('restart')}
                pending={power.isPending}
                onConfirmed={async () => {
                    try {
                        await power.mutateAsync({ signal: 'restart' });
                    } catch {
                        return;
                    }
                    setAsking(false);
                    setSent(true);
                    setTimeout(() => void client.invalidateQueries({ queryKey: ['market', api.uuid, '/installed'] }), 6000);
                    setTimeout(() => setSent(false), 20000);
                }}
            >
                <span className='market-ask'>{t('restart_text')}</span>
                {power.error !== null && (
                    <span className='market-error' role='alert'>
                        {trouble(power.error)}
                    </span>
                )}
            </Dialog.Confirm>
        </>
    );
}

function Bar({ change, start, restart, onClose }: { change: Change; start: Start; restart: boolean; onClose: () => void }) {
    const { t } = useWords();
    const trouble = useTrouble();
    // Opens by itself for whoever waited while the pack was read, not again on every visit.
    const [looking, setLooking] = useState(change.status !== 'review');
    const act = useStartChange<string>('post', (what) => `/changes/${change.id}/${what}`);
    const title = change.about.title;
    const busy = isBusy(change);
    const words = change.status === 'running' || change.status === 'waiting' ? t(`doing.${deed(change)}`, { name: title }) : change.status === 'done' ? t(`did.${change.kind === 'switch' ? (change.about.on ? 'on' : 'off') : deed(change)}`, { name: title }) : t(`states.${change.status}`, { name: title });

    // Only whoever may decide about a pack hears that it waits for a decision.
    if (change.status === 'review' && !change.may) return null;

    return (
        <div className='market-now' data-status={change.status} role='status'>
            <div className='market-now-words'>
                <p className='market-now-title'>
                    <Dot tone={busy || change.status === 'review' ? 'busy' : change.status === 'failed' ? 'bad' : 'good'} /> {words}
                </p>
                {busy && <ProgressBar value={change.status === 'reading' || change.total < 2 ? null : (change.done / change.total) * 100} label={words} />}
                {busy && change.total > 1 && change.status !== 'reading' && <p className='market-quiet'>{t('steps_done', { done: Math.min(change.done + 1, change.total), total: change.total })}</p>}
                {busy && <p className='market-quiet'>{t('may_leave')}</p>}
                {change.trouble && <p className='market-error'>{t(`trouble.${change.trouble.why}`, counted(change.trouble.values))}</p>}
                {act.error && <p className='market-error'>{trouble(act.error)}</p>}
                {['done', 'undone'].includes(change.status) && restart && <p className='market-quiet'>{t('restart_needed')}</p>}
            </div>
            {!busy && (
                <div className='market-now-acts'>
                    {change.status === 'review' && change.may && (
                        <Button size='small' onClick={() => setLooking(true)}>
                            {t('pack.look')}
                        </Button>
                    )}
                    {change.status === 'failed' && change.may && (
                        <Button size='small' disabled={act.isPending} onClick={() => act.mutate('on')}>
                            {t('go_on')}
                        </Button>
                    )}
                    {['done', 'undone'].includes(change.status) && restart && <Restart />}
                    {change.undo && change.may && (change.status !== 'failed' || change.total > 0) && (
                        <Button size='small' isSecondary disabled={act.isPending} onClick={() => act.mutate('undo')}>
                            {t('undo')}
                        </Button>
                    )}
                    {change.status !== 'review' && (
                        <Button size='small' isSecondary onClick={onClose}>
                            {t('close')}
                        </Button>
                    )}
                </div>
            )}
            {change.status === 'review' && change.may && looking && <PackReview change={change} start={start} onClose={() => setLooking(false)} onDrop={onClose} />}
        </div>
    );
}

function PackReview({ change, start, onClose, onDrop }: { change: Change; start: Start; onClose: () => void; onDrop: () => void }) {
    const { t } = useWords();
    const api = useApi();
    const format = useFormat();
    const review = change.about.review!;
    const [aside, setAside] = useState(true);
    const [backup, setBackup] = useState(start.can.backup);
    const [unfit, setUnfit] = useState(false);
    const [dropping, setDropping] = useState(false);
    const go = useStartChange<{ aside: boolean; backup: boolean; unfit: boolean }>('post', () => `/packs/${change.id}`, onClose);
    const loader = review.loader ? (start.software[review.loader] ?? review.loader) : 'Vanilla';

    return (
        <Dialog open onClose={onClose} title={t('pack.title', { name: change.about.names[0] })} description={t('pack.text')}>
            <div className='market-plan'>
                {!review.fits && (
                    <div className='market-unfit'>
                        <p>
                            <Dot tone='bad' /> {t('pack.needs', { needs: [loader, review.loader_version].filter(Boolean).join(' '), game: review.game ?? '?', have: [start.setup.label, start.setup.game].filter(Boolean).join(' ') })}
                        </p>
                        <p className='market-quiet'>{t('pack.software')}</p>
                        <VersionsLink />
                    </div>
                )}
                <dl className='market-sums'>
                    <Sum name={t('pack.files')} value={String(review.files)} />
                    <Sum name={t('pack.extras')} value={String(review.extras)} />
                    <Sum name={t('pack.size')} value={format.size(review.size)} />
                    <Sum name={t('pack.replaced')} value={String(review.replaced)} />
                </dl>
                <ul className='market-remarks'>
                    {review.skipped > 0 && <li>{t('pack.skipped', { count: review.skipped })}</li>}
                    {review.before && review.outdated > 0 && <li>{t('pack.outdated', { name: review.before, count: review.outdated })}</li>}
                    {review.left.length > 0 && <li>{t('pack.left', { names: review.left.slice(0, 5).join(', ') })}</li>}
                </ul>
                {review.replaces.length > 0 && (
                    <details className='market-list'>
                        <summary>{t('pack.replaces')}</summary>
                        <ul>
                            {review.replaces.map((path) => (
                                <li key={path}>
                                    <bdi>{path}</bdi>
                                </li>
                            ))}
                        </ul>
                    </details>
                )}
                <fieldset className='market-offers'>
                    <legend className='market-hidden'>{t('pack.choices')}</legend>
                    {review.others > 0 && (
                        <label>
                            <Checkbox checked={aside} onChange={setAside} />
                            <span>{t('pack.aside', { count: review.others })}</span>
                        </label>
                    )}
                    {start.can.backup && (
                        <label>
                            <Checkbox checked={backup} onChange={setBackup} />
                            <span>{t('pack.backup')}</span>
                        </label>
                    )}
                    {!review.fits && (
                        <label>
                            <Checkbox checked={unfit} onChange={setUnfit} />
                            <span>{t('pack.unfit')}</span>
                        </label>
                    )}
                </fieldset>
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
                <Button isLoading={go.isPending} disabled={go.isPending || dropping || (!review.fits && !unfit)} onClick={() => go.mutate({ aside, backup, unfit })}>
                    {t('install')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

function Sum({ name, value }: { name: string; value: string }) {
    return (
        <div>
            <dt>{name}</dt>
            <dd>{value}</dd>
        </div>
    );
}
