import { http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

type Texts = { [key: string]: string | Texts };
type Say = (key: string, values?: Record<string, string | number>) => string;

const NAME = 'ext-market::ui';

async function load(language: string): Promise<Texts> {
    const { data } = await http.get<Record<string, Record<string, Texts>>>('/locales/locale.json', { params: { locale: language, namespace: NAME } });
    return data[language]?.[NAME] ?? {};
}

function find(texts: Texts, key: string): string | undefined {
    const found = key.split('.').reduce<string | Texts | undefined>((from, part) => (typeof from === 'object' ? from[part] : undefined), texts);
    return typeof found === 'string' ? found : undefined;
}

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * For any language but English the panel asks its own route for two at once ("ar+en"), and that route refuses. People would
 * read the names of the words then, so in that case each language is asked for by itself.
 */
export function useWords(): { t: Say; silent: boolean; locale: string } {
    const { t: panel, locale, ready } = useExtensionTranslation('ui');
    const missing = panel('title') === 'title';
    const language = locale.slice(0, 2).toLowerCase();
    const { data } = useQuery({
        queryKey: ['ext', 'market', 'words', language],
        queryFn: () => Promise.all([load(language).catch((): Texts => ({})), load('en')]),
        // Not before the panel has tried: until then nothing is said rather than the names of the words.
        enabled: ready && missing,
        // Until they are here the page waits. It never shows the names of the words.
        retry: true,
        retryDelay: 2500,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    // Languages count differently: "busy_few" is taken for 3 where the language has such a form.
    const pick = (texts: Texts, key: string, count: unknown) => (typeof count === 'number' ? find(texts, `${key}_${new Intl.PluralRules(locale).select(count)}`) : undefined) ?? find(texts, key);
    const own: Say = (key, values = {}) =>
        data ? (pick(data[0], key, values.count) ?? find(data[1], key) ?? key).replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => String(values[name] ?? all)) : '';
    return { t: missing ? own : panel, silent: missing && !data, locale };
}
