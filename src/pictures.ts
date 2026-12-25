import { http } from '@pterodactyl/sdk';
import { useSyncExternalStore } from 'react';

const BY_ITSELF = '/extensions/market/picture?';
const MOST = 40;

/** Where a picture lies now, by the address we were given. '' while it is asked for, null when there is none. */
const known = new Map<string, string | null>();
const watching = new Set<() => void>();
let wanted: { src: string; size: string }[] = [];

/** All pictures that turn up in the same moment are asked for together: the panel starts once, not once for each of them. */
function ask() {
    const all = wanted;
    wanted = [];
    for (let at = 0; at < all.length; at += MOST) {
        const some = all.slice(at, at + MOST);
        const pictures = some.map(({ src, size }) => ({ ...Object.fromEntries(new URLSearchParams(src.slice(BY_ITSELF.length))), size }));
        http.post<{ pictures: (string | false | null)[] }>('/extensions/market/pictures', { pictures }, { timeout: 30000 })
            .then(({ data }) => some.forEach(({ src }, one) => known.set(src, data.pictures[one] === false ? null : (data.pictures[one] ?? src))))
            // Then each goes the old way by itself.
            .catch(() => some.forEach(({ src }) => known.set(src, src)))
            .finally(() => watching.forEach((tell) => tell()));
    }
}

function find(src: string, size: string): string | null {
    if (!src.startsWith(BY_ITSELF)) return src;
    const there = known.get(src);
    if (there !== undefined) return there || null;
    known.set(src, '');
    if (wanted.push({ src, size }) === 1) setTimeout(ask);
    return null;
}

const watch = (tell: () => void) => {
    watching.add(tell);
    return () => void watching.delete(tell);
};

/** The address to show, null until it is known or when there is no picture. */
export const usePicture = (src: string | null, size: 'small' | 'wide') => useSyncExternalStore(watch, () => (src ? find(src, size) : null));
