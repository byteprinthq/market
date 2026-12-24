import './styles.css';
import { definePterodactylExtension, http, type ScreenContext } from '@pterodactyl/sdk';
import { useSuspenseQuery } from '@tanstack/react-query';
import { useOpen, useSaid } from './plans';

/** The menu shows Market only where it has something for the server (Setup::concerns). */
function useIsHere({ server }: ScreenContext): boolean {
    const uuid = server?.attributes.uuid;
    // Where Plans has closed Market, its own question would be refused: it is not asked.
    const open = useOpen('market', server);

    const said = useSaid<{ here: boolean }>('market', uuid);
    const asks = open && !said;
    const { data } = useSuspenseQuery({
        queryKey: ['market', uuid, '/here', asks],
        queryFn: async () => (uuid && asks ? (await http.get<{ here: boolean }>(`/api/client/servers/${uuid}/extensions/market/here`)).data.here : false),
        staleTime: 600_000,
        retry: false,
    });
    return open && (said?.here ?? data);
}

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('main', () => import('./Page'), { visible: useIsHere });
    },
});
