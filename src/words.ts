import { useCurrentUser } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import files from 'virtual:words';

export type Texts = { [key: string]: string | Texts };
type Say = (key: string, values?: Record<string, string | number>) => string;

const there: Record<string, Texts> = {};
const known = (locale: string) => (files[locale.slice(0, 2).toLowerCase()] ? locale.slice(0, 2).toLowerCase() : 'en');

/** The words of resources/lang/<language>/ui.php lie beside this file, made by scripts/lang.mjs: the panel is never started for them. */
const load = async (language: string) => (there[language] ??= await files[language]());

/** Fetched together with the page, so it can speak from its first moment. */
export const wordsOfReader = () => {
    const page = window as unknown as { PterodactylUser?: { language?: string }; SiteConfiguration?: { locale?: string } };
    return load(known(page.PterodactylUser?.language || page.SiteConfiguration?.locale || 'en'));
};

function find(texts: Texts, key: string): string | undefined {
    const found = key.split('.').reduce<string | Texts | undefined>((from, part) => (typeof from === 'object' ? from[part] : undefined), texts);
    return typeof found === 'string' ? found : undefined;
}

/** Text for people never stands in the code. */
export function useWords(): { t: Say; silent: boolean; locale: string; dir: 'rtl' | undefined } {
    const locale = useCurrentUser().language || 'en';
    const language = known(locale);
    // Only for somebody who changes the language while the panel is open; the first one is there already.
    const { data = there[language] } = useQuery({
        queryKey: ['ext', 'market', 'words', language],
        queryFn: () => load(language),
        initialData: () => there[language],
        retry: true,
        retryDelay: 2500,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    // Languages count differently: "busy_few" is taken for 3 where the language has such a form.
    const pick = (key: string, count: unknown) => (typeof count === 'number' ? find(data!, `${key}_${new Intl.PluralRules(locale).select(count)}`) : undefined) ?? find(data!, key);
    // The panel itself always reads from left to right, so the page says how its own words run.
    const dir = language === 'ar' ? 'rtl' : undefined;
    // Names, versions and folders keep their own direction inside an Arabic sentence.
    const put = (value: string | number) => (dir && typeof value === 'string' ? `\u2068${value}\u2069` : String(value));
    const t: Say = (key, values = {}) => (data ? (pick(key, values.count) ?? key).replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => (values[name] === undefined ? all : put(values[name]!))) : '');

    return { t, silent: !data, locale, dir };
}
