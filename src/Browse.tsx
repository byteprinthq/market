import { Badge, Button, Input, NamedIcon, Select, Switch } from '@pterodactyl/sdk';
import { useEffect, useState } from 'react';
import { useAsk, usePlace, useSoon, type Filters, type Found, type Hit, type Kind, type Place, type Start } from './api';
import { Install } from './Plan';
import { Dot, Nothing, Out, Picture, Problem, Segments, useFormat, Waiting } from './parts';
import { useWords } from './words';

/** What is chosen, or what fits best when nothing is. */
export function choice(start: Start, place: Place): { source: string; type: Kind } {
    const types = start.setup.types.filter((type) => start.sources.some((source) => source.types.includes(type)));
    const type = place.type && types.includes(place.type) ? place.type : (types[0] ?? 'plugin');
    const sources = start.sources.filter((source) => source.types.includes(type));
    const source = sources.find((one) => one.id === place.source) ?? sources[0];

    return { type, source: source?.id ?? '' };
}

export default function Browse({ start }: { start: Start }) {
    const { t, locale } = useWords();
    const format = useFormat();
    const [place, go] = usePlace();
    const { type, source } = choice(start, place);
    const barred = [...start.barred.kinds.map((kind) => t(`kinds.${kind}`)), ...start.barred.sources];
    const [text, setText] = useState(place.q ?? '');
    const page = place.page ?? 1;
    const filters = useAsk<Filters>('/filters', { source, type }, { stale: 3_600_000 });
    const sorts = start.sources.find((one) => one.id === source)?.sorts ?? [];
    const sort = place.sort && sorts.includes(place.sort) ? place.sort : (sorts[0] ?? 'relevance');
    const found = useAsk<Found>('/search', { source, type, q: place.q ?? '', sort, tag: place.tag ?? '', fitting: place.all ? 0 : 1, page }, { keep: true, stale: 300_000 });
    const types = start.setup.types.filter((one) => start.sources.some((from) => from.types.includes(one)));
    const sources = start.sources.filter((one) => one.types.includes(type));

    // Typing asks after a short rest; Enter asks at once.
    useEffect(() => {
        if (text === (place.q ?? '')) return;
        const later = setTimeout(() => go({ ...place, q: text, page: undefined }, true), 400);
        return () => clearTimeout(later);
    });
    // Back and forward change the address, and the field follows.
    useEffect(() => setText(place.q ?? ''), [place.q]);

    return (
        <section className='market-browse'>
            {start.up_to > 0 && <p className='market-up-to market-quiet'>{t('up_to', { mb: start.up_to })}</p>}
            {barred.length > 0 && <p className='market-barred market-quiet'>{t('barred', { names: new Intl.ListFormat(locale, { type: 'unit' }).format(barred) })}</p>}
            <form
                className='market-search'
                role='search'
                onSubmit={(event) => {
                    event.preventDefault();
                    go({ ...place, q: text, page: undefined }, true);
                }}
            >
                <NamedIcon name='search' size={18} aria-hidden />
                <Input type='search' value={text} maxLength={100} onChange={(event) => setText(event.currentTarget.value)} placeholder={t(`search.${type}`)} aria-label={t(`search.${type}`)} />
            </form>
            <div className='market-filters'>
                <Segments className='market-kinds' label={t('kind')} value={type} options={types.map((value) => ({ value, label: t(`kinds.${value}`) }))} onChange={(value) => go({ type: value, q: place.q, all: place.all, source: place.source })} />
                <Segments label={t('source')} value={source} options={sources.map((one) => ({ value: one.id, label: one.name }))} onChange={(value) => go({ type, q: place.q, all: place.all, source: value })} />
                <div className='market-filters-more'>
                    {(filters.data?.tags.length ?? 0) > 0 && (
                        <div className='market-pick'>
                            <Select value={place.tag ?? ''} onChange={(value) => go({ ...place, tag: String(value), page: undefined })} options={[{ value: '', label: t('tag_all') }, ...filters.data!.tags.map((value) => ({ value, label: tagName(value) }))]} />
                        </div>
                    )}
                    {sorts.length > 1 && (
                        <div className='market-pick'>
                            <Select value={sort} onChange={(value) => go({ ...place, sort: String(value), page: undefined })} options={sorts.map((value) => ({ value, label: t(`sorts.${value}`) }))} />
                        </div>
                    )}
                    {!['umod', 'thunderstore', 'spiget'].includes(source) && <Switch checked={!place.all} onChange={(on) => go({ ...place, all: !on, page: undefined })} label={t('only_fitting')} />}
                </div>
            </div>
            {source === 'spiget' && <p className='market-hint'>{t('spiget_hint')}</p>}
            {found.isPending ? (
                <Waiting rows={6} tall />
            ) : found.error ? (
                <Problem error={found.error} again={() => void found.refetch()} />
            ) : found.data.hits.length === 0 ? (
                <Nothing title={t('none')} text={place.all ? t('none_text') : t('none_fitting')}>
                    {!place.all && (
                        <Button isSecondary onClick={() => go({ ...place, all: true, page: undefined })}>
                            {t('show_all')}
                        </Button>
                    )}
                    {sources
                        .filter((one) => one.id !== source)
                        .map((one) => (
                            <Button key={one.id} isSecondary onClick={() => go({ type, q: place.q, source: one.id })}>
                                {t('look_at', { name: one.name })}
                            </Button>
                        ))}
                </Nothing>
            ) : (
                <>
                    <p className='market-count' role='status'>
                        {t('found', { count: format.whole(found.data.total) })}
                    </p>
                    <ul className='market-hits' data-old={found.isPlaceholderData}>
                        {found.data.hits.map((hit) => (
                            <Card key={`${hit.source}:${hit.id}`} hit={hit} type={type} may={type === 'modpack' ? start.can.packs : start.can.install} onOpen={() => go({ ...place, type, source, project: hit.id })} />
                        ))}
                    </ul>
                    <Pages page={page} pages={found.data.pages} onChange={(next) => go({ ...place, page: next === 1 ? undefined : next })} />
                </>
            )}
        </section>
    );
}

export const tagName = (tag: string) => tag.replace(/[-_]/g, ' ').replace(/^\w/, (letter) => letter.toUpperCase());

function Card({ hit, type, may, onOpen }: { hit: Hit; type: Kind; may: boolean; onOpen: () => void }) {
    const { t } = useWords();
    const format = useFormat();
    const soon = useSoon({ source: hit.source, type, id: hit.id });

    return (
        <li className='market-hit'>
            <Picture src={hit.icon} size={48} />
            <div className='market-hit-words'>
                <h3>
                    <button type='button' translate='no' className='market-hit-open' onClick={onOpen} {...soon}>
                        {hit.title}
                    </button>
                    {hit.author && <span className='market-hit-author' translate='no'>{hit.author}</span>}
                </h3>
                <p className='market-hit-text' translate='no'>{hit.text}</p>
                <ul className='market-facts'>
                    <li title={t('downloads')}>
                        <NamedIcon name='download' size={13} aria-hidden />
                        <span className='market-hidden'>{t('downloads')}</span> {format.count(hit.downloads)}
                    </li>
                    <li title={`${t('updated')} ${format.day(hit.updated)}`}>
                        <NamedIcon name='clock' size={13} aria-hidden />
                        <span className='market-hidden'>{t('updated')}</span> {format.ago(hit.updated)}
                    </li>
                    {hit.range && (
                        <li className='market-range' title={t('made_for')}>
                            <bdi>{hit.range}</bdi>
                        </li>
                    )}
                    {hit.tags.slice(0, 2).map((tag) => (
                        <li key={tag} className='market-tag'>
                            {tagName(tag)}
                        </li>
                    ))}
                </ul>
                {(hit.fits === 'version' || hit.fits === 'software') && (
                    <p className='market-hit-fit'>
                        <Dot tone='busy' /> {t(`fits.${hit.fits}`)}
                    </p>
                )}
            </div>
            <div className='market-hit-act'>
                {hit.here !== null ? (
                    <span className='market-here'>
                        <Dot tone='good' /> {t('installed')}
                    </span>
                ) : hit.away ? (
                    hit.link && <Out href={hit.link}>{t('to_page')}</Out>
                ) : (
                    may && <Install one={{ source: hit.source, project: hit.id, type: hit.type }} name={hit.title} small />
                )}
            </div>
        </li>
    );
}

export function Pages({ page, pages, onChange }: { page: number; pages: number; onChange: (page: number) => void }) {
    const { t } = useWords();
    if (pages < 2) return null;

    return (
        <nav className='market-pages' aria-label={t('pages')}>
            <Button isSecondary size='small' disabled={page <= 1} onClick={() => onChange(page - 1)}>
                {t('before')}
            </Button>
            <span>{t('page_of', { page, pages })}</span>
            <Button isSecondary size='small' disabled={page >= pages} onClick={() => onChange(page + 1)}>
                {t('next')}
            </Button>
        </nav>
    );
}

export function Channel({ channel }: { channel: string }) {
    const { t } = useWords();

    return channel === 'release' ? null : (
        <Badge tone='warning' size='sm'>
            {t(`channels.${channel}`)}
        </Badge>
    );
}
