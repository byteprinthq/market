import { Button, Dialog } from '@pterodactyl/sdk';
import { useMutation } from '@tanstack/react-query';
import { useState } from 'react';
import { useApi, useAsk, type KeptFolder } from './api';
import { beside, Dot, Problem, useFormat } from './parts';
import { mark } from './mark';
import { useWords } from './words';

/** Folders that were put aside whole, how much of the disk they take, and a way to delete them. Not there when there are none. */
export function Kept() {
    const { t } = useWords();
    const format = useFormat();
    const [asked, setAsked] = useState<KeptFolder | null>(null);
    const found = useAsk<{ kept: KeptFolder[]; may: boolean }>('/kept', undefined, { stale: 0 });
    const kept = found.data?.kept ?? [];
    if (kept.length === 0) return null;
    const total = kept.reduce((sum, one) => sum + (one.size ?? 0), 0);

    return (
        <section className='market-kept'>
            <h2>{t('kept.title')}</h2>
            <p className='market-quiet'>
                {t('kept.text')} {t(kept.some((one) => one.size === null) ? 'kept.total_least' : 'kept.total', { size: format.size(total) })}
            </p>
            <ul className='market-changes'>
                {kept.map((one) => (
                    <li key={one.name} className='market-change'>
                        <div>
                            <p className='market-now-title'>
                                <bdi>{one.name}</bdi>
                            </p>
                            <p className='market-facts'>
                                <span>{one.size === null ? t('kept.unknown') : format.size(one.size)}</span>
                                <span>{t(`kept.${one.why}`)}</span>
                            </p>
                        </div>
                        {found.data?.may && (
                            <div className='market-now-acts'>
                                <Button size='small' isSecondary aria-label={beside(t('kept.delete'), one.name)} onClick={() => setAsked(one)}>
                                    {t('kept.delete')}
                                </Button>
                            </div>
                        )}
                    </li>
                ))}
            </ul>
            {asked && (
                <Ask
                    one={asked}
                    onClose={(gone) => {
                        setAsked(null);
                        if (gone) void found.refetch();
                    }}
                />
            )}
        </section>
    );
}

function Ask({ one, onClose }: { one: KeptFolder; onClose: (gone: boolean) => void }) {
    const { t, dir } = useWords();
    const format = useFormat();
    const api = useApi();
    const go = useMutation({ mutationFn: () => api.send('delete', '/kept', { name: one.name }), onSuccess: () => onClose(true) });

    return (
        <Dialog open onClose={() => onClose(false)} title={t('kept.ask', { name: one.name })} description={one.size === null ? t('kept.ask_text') : t('kept.ask_size', { size: format.size(one.size) })}>
            <div ref={mark} dir={dir} className='market-plan'>
                {one.needed && (
                    <p className='market-unfit'>
                        <Dot tone='bad' /> {t('kept.ask_needed')}
                    </p>
                )}
                {go.error && <Problem error={go.error} />}
            </div>
            <Dialog.Footer>
                <Button isSecondary disabled={go.isPending} onClick={() => onClose(false)}>
                    {t('cancel')}
                </Button>
                <Button isLoading={go.isPending} disabled={go.isPending} onClick={() => go.mutate()}>
                    {t('kept.delete')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
