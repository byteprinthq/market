import { Button, NamedIcon } from '@pterodactyl/sdk';
import { useSyncExternalStore, useState } from 'react';
import { useApi, type Wanted } from './api';
import { MergeDialog } from './Merged';
import { PlanDialog } from './Plan';
import { useWords } from './words';

type One = Wanted & { name: string };

/** The plan takes no more at once. */
const MOST = 30;
const none: One[] = [];
const lists = new Map<string, One[]>();
const heard = new Set<() => void>();
const place = (server: string) => `market:basket:${server}`;

function read(server: string): One[] {
    let list = lists.get(server);
    if (!list) {
        try {
            const kept: unknown = JSON.parse(sessionStorage.getItem(place(server)) ?? '[]');
            list = Array.isArray(kept) ? (kept as One[]).filter((one) => typeof one?.project === 'string' && typeof one.source === 'string' && typeof one.name === 'string').slice(0, MOST) : none;
        } catch {
            list = none;
        }
        lists.set(server, list);
    }
    return list;
}

function write(server: string, list: One[]) {
    lists.set(server, list);
    try {
        sessionStorage.setItem(place(server), JSON.stringify(list));
    } catch {
        // Then it is only kept until the page is loaded anew.
    }
    heard.forEach((tell) => tell());
}

const listen = (tell: () => void) => {
    heard.add(tell);
    return () => void heard.delete(tell);
};

/** Collected while looking around and installed together: one plan for all, so that what they need fits all of them. */
export function useBasket() {
    const { uuid } = useApi();
    const list = useSyncExternalStore(listen, () => read(uuid));
    const same = (one: Wanted) => (other: Wanted) => other.source === one.source && other.project === one.project;

    return {
        list,
        full: list.length >= MOST,
        has: (one: Wanted) => list.some(same(one)),
        turn: (one: One) => {
            const now = read(uuid);
            write(uuid, now.some(same(one)) ? now.filter((other) => !same(one)(other)) : [...now, one].slice(0, MOST));
        },
        drop: (some: One[]) => write(uuid, read(uuid).filter((one) => !some.some(same(one)))),
        clear: () => write(uuid, none),
    };
}

export function Collect({ one, name }: { one: Wanted; name: string }) {
    const { t } = useWords();
    const basket = useBasket();
    const has = basket.has(one);
    if (one.type === 'modpack') return null;

    return (
        <button type='button' className='market-icon-button market-collect' disabled={!has && basket.full} aria-pressed={has} aria-label={`${t(has ? 'basket.out' : 'basket.in')}: ${name}`} title={t(has ? 'basket.out' : 'basket.in')} onClick={() => basket.turn({ ...one, name })}>
            <NamedIcon name={has ? 'list-x' : 'list-plus'} size={18} aria-hidden />
        </button>
    );
}

export function Basket() {
    const { t } = useWords();
    const basket = useBasket();
    const [open, setOpen] = useState<'files' | 'packs' | null>(null);
    if (basket.list.length === 0) return null;
    // Resource packs are put together, because a server can only name one; everything else is installed as files.
    const packs = basket.list.filter((one) => one.type === 'resourcepack');
    const files = basket.list.filter((one) => one.type !== 'resourcepack');

    return (
        <div className='market-bar market-basket'>
            <p>
                <strong>{t('basket.count', { count: basket.list.length })}</strong> <bdi className='market-quiet'>{basket.list.map((one) => one.name).join(', ')}</bdi>
            </p>
            <div className='market-bar-acts'>
                <Button size='small' isSecondary onClick={basket.clear}>
                    {t('basket.clear')}
                </Button>
                {packs.length > 0 && (
                    <Button size='small' isSecondary={files.length > 0} onClick={() => setOpen('packs')}>
                        {t('merge.open')}
                    </Button>
                )}
                {files.length > 0 && (
                    <Button size='small' onClick={() => setOpen('files')}>
                        {t('basket.go')}
                    </Button>
                )}
            </div>
            {open === 'files' && <PlanDialog wanted={files.map(({ name: _, ...one }) => one)} onClose={() => setOpen(null)} onStarted={() => basket.drop(files)} />}
            {open === 'packs' && <MergeDialog more={packs.map(({ name: title, source, project, version }) => ({ title, source, project, version }))} onClose={() => setOpen(null)} onStarted={() => basket.drop(packs)} />}
        </div>
    );
}
