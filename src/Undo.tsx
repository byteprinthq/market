import { Button, Dialog } from '@pterodactyl/sdk';
import { useState } from 'react';
import type { Change } from './api';
import { mark } from './mark';
import { useWords } from './words';

/** One press for a plugin. A pack stops the server and may change its software and world, so that one asks first. */
export function Undo({ change, isPending, onUndo }: { change: Change; isPending: boolean; onUndo: () => void }) {
    const { t, dir } = useWords();
    const [asking, setAsking] = useState(false);
    const large = change.whole;

    return (
        <>
            <Button size='small' isSecondary disabled={isPending} onClick={() => (large ? setAsking(true) : onUndo())}>
                {t('undo')}
            </Button>
            {large && (
                <Dialog.Confirm
                    open={asking}
                    onClose={() => setAsking(false)}
                    title={t('undo_title', { name: change.about.title })}
                    confirm={t('undo')}
                    onConfirmed={() => {
                        setAsking(false);
                        onUndo();
                    }}
                >
                    <span ref={mark} dir={dir} className='market-ask'>{t(['pack', 'unpack'].includes(change.kind) ? 'undo_text' : 'undo_text_short')}</span>
                </Dialog.Confirm>
            )}
        </>
    );
}
