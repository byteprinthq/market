import { Button, Checkbox, Dialog } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useStartChange, type HereFile, type Start } from './api';
import { mark } from './mark';
import { useTrouble } from './parts';
import { useWords } from './words';

type Act = 'on' | 'off' | 'remove';

/** What can be done with the marked files. Each is one change, so all of it can be taken back together. */
export function Several({ files, all, may, names, onUpdate, onAgain, onAll, onDone }: { files: HereFile[]; all: number; may: Start['can']; names: (file: HereFile) => string; onUpdate?: () => void; onAgain?: () => void; onAll: () => void; onDone: () => void }) {
    const { t } = useWords();
    const [act, setAct] = useState<Act | null>(null);
    const can: Record<Act, HereFile[]> = { on: files.filter((one) => one.off && !one.folder), off: files.filter((one) => !one.off && !one.folder), remove: files };

    return (
        <div className='market-bar market-several'>
            <p role='status'>{t('several.count', { count: files.length })}</p>
            <div className='market-bar-acts'>
                {files.length < all && (
                    <Button size='small' isSecondary onClick={onAll}>
                        {t('several.all')}
                    </Button>
                )}
                {onUpdate && (
                    <Button size='small' onClick={onUpdate}>
                        {t('update')}
                    </Button>
                )}
                {onAgain && (
                    <Button size='small' isSecondary onClick={onAgain}>
                        {t('several.again')}
                    </Button>
                )}
                {may.manage &&
                    (['on', 'off', 'remove'] as const).map(
                        (one) =>
                            can[one].length > 0 && (
                                <Button key={one} size='small' isSecondary onClick={() => setAct(one)}>
                                    {t(one === 'remove' ? 'remove' : `several.${one}`)}
                                </Button>
                            ),
                    )}
                <Button size='small' isSecondary onClick={onDone}>
                    {t('several.end')}
                </Button>
            </div>
            {act && <Ask act={act} files={can[act]} may={may} names={names} onClose={() => setAct(null)} onDone={onDone} />}
        </div>
    );
}

function Ask({ act, files, may, names, onClose, onDone }: { act: Act; files: HereFile[]; may: Start['can']; names: (file: HereFile) => string; onClose: () => void; onDone: () => void }) {
    const { t, dir } = useWords();
    const trouble = useTrouble();
    const [restart, setRestart] = useState(false);
    const go = useStartChange<{ paths: string[]; on?: boolean; restart: boolean }>('post', () => (act === 'remove' ? '/remove' : '/switch'), onDone);

    return (
        <Dialog open onClose={onClose} title={t(`several.${act}_title`, { count: files.length })}>
            <div ref={mark} dir={dir} className='market-plan'>
                <ul className='market-names'>
                    {files.map((file) => (
                        <li key={file.path}>
                            <bdi>{names(file)}</bdi>
                        </li>
                    ))}
                </ul>
                <p className='market-quiet'>{t(act === 'remove' ? 'remove_text' : 'several.switch_text')}</p>
                {may.restart && <Restarting on={restart} set={setRestart} />}
                {go.error && (
                    <p className='market-error' role='alert'>
                        {trouble(go.error)}
                    </p>
                )}
            </div>
            <Dialog.Footer>
                <Button isSecondary onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={go.isPending} disabled={go.isPending} onClick={() => go.mutate({ paths: files.slice(0, 100).map((one) => one.path), ...(act === 'remove' ? {} : { on: act === 'on' }), restart })}>
                    {t(act === 'remove' ? 'remove' : `several.${act}`)}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

/** Start with it at once, and take it back when the server does not come up. */
export function Restarting({ on, set }: { on: boolean; set: (on: boolean) => void }) {
    const { t } = useWords();

    return (
        <label className='market-pack-check'>
            <Checkbox checked={on} onChange={set} />
            <span>
                {t('guard.ask')}
                <small className='market-quiet'>{t('guard.text')}</small>
            </span>
        </label>
    );
}
