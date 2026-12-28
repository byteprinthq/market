import { Button, Dialog, ProgressBar, useSendServerPower, useServerPermission } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { deed, isBusy, useApi, useAsk, useRefresh, useStartChange, useInstalled, type Change, type Start } from './api';
import { AddonReview } from './Addons';
import { ByHand, PackReview } from './Pack';
import { counted, Dot, useTrouble } from './parts';
import { Undo } from './Undo';
import { mark } from './mark';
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
    const here = useInstalled();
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
export function useAskCurrent(running: string | null): string {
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
    const { t, dir } = useWords();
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
                <span ref={mark} dir={dir} className='market-ask'>{t('restart_text')}</span>
                {power.error !== null && (
                    <span className='market-error' role='alert'>
                        {trouble(power.error)}
                    </span>
                )}
            </Dialog.Confirm>
        </>
    );
}

/** What became of a change the server did not start with. */
export function Fell({ change }: { change: Change }) {
    const { t } = useWords();
    const { fell, stays, said } = change.about;
    if (!fell && !(change.status === 'failed' && change.trouble?.why === 'crashed')) return null;

    return (
        <>
            {fell && <p>{t(change.status === 'undone' ? 'guard.back' : 'guard.going_back')}</p>}
            {stays && <p>{t(`guard.stays_${stays}`)}</p>}
            {(said?.length ?? 0) > 0 && (
                <details className='market-list'>
                    <summary>{t('guard.said')}</summary>
                    <pre className='market-said' dir='ltr'>{said!.join('\n')}</pre>
                </details>
            )}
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
                {busy && <ProgressBar tone='accent' value={change.status === 'reading' || change.total < 2 ? null : (change.done / change.total) * 100} label={words} />}
                {busy && change.total > 1 && change.status !== 'reading' && <p className='market-quiet'>{t('steps_done', { done: Math.min(change.done + 1, change.total), total: change.total })}</p>}
                {busy && change.step && ['stop', 'backup', 'software', 'start', 'ask'].includes(change.step) && <p>{t(`now.${change.step === 'start' && change.status === 'undoing' ? 'stop' : change.step}`)}</p>}
                {busy && <p className='market-quiet'>{t('may_leave')}</p>}
                {change.about.note && change.status === (change.about.note === 'port' ? 'undone' : 'done') && <p>{t(`pack.note_${change.about.note}`)}</p>}
                {change.status === 'done' && change.kind === 'pack' && <ByHand files={change.about.review?.byhand} />}
                {change.status === 'failed' && ['pack', 'unpack'].includes(change.kind) && <p className='market-quiet'>{t('pack.all_back')}</p>}
                <Fell change={change} />
                {change.trouble && <p className='market-error'>{t(`trouble.${change.trouble.why}`, counted(change.trouble.values))}</p>}
                {act.error && <p className='market-error'>{trouble(act.error)}</p>}
                {['done', 'undone'].includes(change.status) && restart && <p className='market-quiet'>{t('restart_needed')}</p>}
            </div>
            {change.cancel && change.may && (
                <div className='market-now-acts'>
                    <Button size='small' isSecondary disabled={act.isPending} onClick={() => act.mutate('cancel')}>
                        {t('stop_it')}
                    </Button>
                </div>
            )}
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
                        <Undo change={change} isPending={act.isPending} onUndo={() => act.mutate('undo')} />
                    )}
                    {change.status !== 'review' && (
                        <Button size='small' isSecondary onClick={onClose}>
                            {t('close')}
                        </Button>
                    )}
                </div>
            )}
            {change.status === 'review' && change.may && looking && change.kind === 'addons' && <AddonReview change={change} onClose={() => setLooking(false)} onDrop={onClose} />}
            {change.status === 'review' && change.may && looking && change.kind !== 'addons' && <PackReview change={change} start={start} onClose={() => setLooking(false)} onDrop={onClose} />}
        </div>
    );
}
