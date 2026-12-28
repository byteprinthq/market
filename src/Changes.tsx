import { Button } from '@pterodactyl/sdk';
import { deed, isBusy, useAsk, useStartChange, type Change } from './api';
import { counted, Dot, Nothing, Problem, useFormat, useTrouble, Waiting } from './parts';
import { Kept } from './Kept';
import { Fell, useAskCurrent } from './Running';
import { Undo } from './Undo';
import { useWords } from './words';

export default function Changes({ running }: { running: string | null }) {
    const { t } = useWords();
    const found = useAsk<{ changes: Change[] }>('/changes', undefined, { stale: 0, every: (data) => (data?.changes.some(isBusy) ? 2500 : false) });

    // What stands above the tabs' content right now is not said a second time in the list.
    const above = useAskCurrent(running);

    if (found.isPending) return <Waiting rows={5} />;
    if (found.error) return <Problem error={found.error} again={() => void found.refetch()} />;

    return (
        <div className='market-history'>
            {found.data.changes.length === 0 ? (
                <Nothing title={t('no_changes')} text={t('no_changes_yet')} />
            ) : (
                <ul className='market-changes'>
                    {found.data.changes.filter((change) => change.id !== above).map((change) => (
                        <Row key={change.id} change={change} />
                    ))}
                </ul>
            )}
            {!found.data.changes.some(isBusy) && <Kept />}
        </div>
    );
}

function Row({ change }: { change: Change }) {
    const { t } = useWords();
    const format = useFormat();
    const trouble = useTrouble();
    const act = useStartChange<string>('post', (what) => `/changes/${change.id}/${what}`);
    const kind = change.kind === 'switch' ? (change.about.on ? 'on' : 'off') : deed(change);
    const stuck = isBusy(change) ? null : change.status === 'failed' && change.total === 0 ? t('stuck.nothing') : change.stuck ? t(`stuck.${change.stuck.why}`, { name: change.stuck.name }) : change.undo && !change.may ? t('stuck.may') : null;
    const busy = isBusy(change);

    return (
        <li className='market-change'>
            <div>
                <p className='market-now-title'>
                    <Dot tone={busy || change.status === 'review' ? 'busy' : change.status === 'failed' ? 'bad' : change.status === 'undone' ? 'off' : 'good'} />{' '}
                    {['done', 'undone'].includes(change.status) ? t(`did.${kind}`, { name: change.about.title }) : t(`states.${change.status === 'waiting' ? 'running' : change.status}`, { name: change.about.title })}
                </p>
                <p className='market-facts'>
                    <time dateTime={change.at} title={format.time(change.at)}>
                        {format.ago(change.at)}
                    </time>
                    {change.person && <span>{change.person}</span>}
                    {change.status === 'undone' && <span>{t('taken_back')}</span>}
                </p>
                {change.about.names.length > 1 && (
                    <details className='market-list'>
                        <summary>{t('what', { count: change.about.names.length })}</summary>
                        <ul>
                            {change.about.names.map((name) => (
                                <li key={name}>{name}</li>
                            ))}
                        </ul>
                    </details>
                )}
                <Fell change={change} />
                {change.trouble && <p className='market-error'>{t(`trouble.${change.trouble.why}`, counted(change.trouble.values))}</p>}
                {stuck && <p className='market-quiet'>{stuck}</p>}
                {act.error && (
                    <p className='market-error' role='alert'>
                        {trouble(act.error)}
                    </p>
                )}
            </div>
            {change.may && !busy && (
                <div className='market-now-acts'>
                    {change.status === 'failed' && (
                        <Button size='small' isSecondary disabled={act.isPending} onClick={() => act.mutate('on')}>
                            {t('go_on')}
                        </Button>
                    )}
                    {change.undo && (change.status !== 'failed' || change.total > 0) && (
                        <Undo change={change} isPending={act.isPending} onUndo={() => act.mutate('undo')} />
                    )}
                </div>
            )}
        </li>
    );
}
