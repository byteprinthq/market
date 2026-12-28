import './styles.css';
import { useEffect } from 'react';
import { definePterodactylExtension, http, type ScreenContext } from '@pterodactyl/sdk';
import { useQueryClient, useSuspenseQuery, type QueryClient } from '@tanstack/react-query';
import { ahead } from './ahead';
import { askEarly, startOptions } from './api';
import { useOpen, useSaid } from './plans';
import { wordsOfReader } from './words';
import { named } from './named';

/** The page and its words, at the same time. */
const page = () => Promise.all([import('./Page'), wordsOfReader()]).then(([one]) => one);

/** The server whose menu stands there now, when Market has something for it. */
let now: { client: QueryClient; uuid: string } | null = null;

/** The menu shows Market only where it has something for the server (Setup::concerns). */
function useIsHere({ server }: ScreenContext): boolean {
    const uuid = server?.attributes.uuid;
    // Where Plans has closed Market, its own question would be refused: it is not asked.
    const open = useOpen('market', server);

    const said = useSaid<{ here: boolean; new?: number }>('market', uuid);
    const asks = open && !said;
    const { data } = useSuspenseQuery({
        queryKey: ['market', uuid, '/here', asks],
        queryFn: async () => (uuid && asks ? (await http.get<{ here: boolean }>(`/api/client/servers/${uuid}/extensions/market/here`)).data.here : false),
        // Nothing to ask: known at once. Otherwise the whole page would wait for this answer and be drawn again.
        initialData: uuid && asks ? undefined : false,
        staleTime: 600_000,
        retry: false,
    });
    const here = open && (said?.here ?? data);
    const client = useQueryClient();
    useEffect(() => {
        now = here && uuid ? { client, uuid } : null;
    }, [here, uuid, client]);

    return here;
}

/** How many newer versions the daily look found. Said by the panel's own answer about the server, so nothing is asked for it. */
function useNew({ server }: ScreenContext): number | null {
    return useSaid<{ new?: number }>('market', server?.attributes.uuid)?.new || null;
}

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('main', named(page), { visible: useIsHere, badge: useNew });
        const { pathname, search } = window.location;
        const at = /^\/server\/([\w-]+)\/market\/?$/.exec(pathname)?.[1];
        // An address with something special in it is read by the page itself.
        if (at && !search.includes('%22')) {
            void page().catch(() => undefined);
            askEarly(at, Object.fromEntries(new URLSearchParams(search)));
        }
        ahead(/^\/server\/[\w-]+\/market$/, () => {
            void page().catch(() => undefined);
            if (now) void now.client.prefetchQuery(startOptions(now.client, now.uuid, {}));
        });
    },
});
