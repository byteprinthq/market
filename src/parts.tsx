import { Button, httpErrorToHuman, NamedIcon } from '@pterodactyl/sdk';
import { useState, type ReactNode } from 'react';
import type { Rich } from './api';
import { usePicture } from './pictures';
import { useWords } from './words';

/** A picture of a project. The place is kept free from the start, and a missing one is no hole. */
export function Picture({ src: from, size = 44 }: { src: string | null; size?: number }) {
    const [broken, setBroken] = useState<string | null>(null);
    const src = usePicture(from, 'small');

    return (
        <span className='market-picture' style={{ width: size, height: size }} aria-hidden>
            {src && broken !== src ? <img src={src} alt='' width={size} height={size} decoding='async' onError={() => setBroken(src)} /> : <NamedIcon name='package' size={size * 0.62} strokeWidth={1.5} />}
        </span>
    );
}

export function useFormat() {
    const { locale } = useWords();

    return {
        count: (value: number) => new Intl.NumberFormat(locale, { notation: 'compact', maximumFractionDigits: 1 }).format(value),
        whole: (value: number) => new Intl.NumberFormat(locale).format(value),
        size: (bytes: number) => {
            if (bytes >= 1073741824) return new Intl.NumberFormat(locale, { style: 'unit', unit: 'gigabyte', maximumFractionDigits: 1 }).format(bytes / 1073741824);
            const step = bytes >= 1048576 ? 2 : 1;
            return new Intl.NumberFormat(locale, { style: 'unit', unit: step === 2 ? 'megabyte' : 'kilobyte', maximumFractionDigits: step === 2 ? 1 : 0 }).format(step === 2 ? bytes / 1048576 : Math.max(1, bytes / 1024));
        },
        ago: (date: string) => {
            const seconds = (Date.parse(date) - Date.now()) / 1000;
            if (!Number.isFinite(seconds)) return '';
            const [unit, length] = ([['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]] as const).find(([, length]) => Math.abs(seconds) >= length) ?? (['minute', 60] as const);
            return new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(Math.round(seconds / length), unit);
        },
        // The month in words: 10/12 is two different days, depending on who reads it.
        day: (date: string) => (Number.isFinite(Date.parse(date)) ? new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(date)) : ''),
        time: (date: string) => (Number.isFinite(Date.parse(date)) ? new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(new Date(date)) : ''),
    };
}

type Values = Record<string, string | number>;

/** The number a sentence has to agree with is called count for the words. */
export const counted = (values: Values = {}): Values => ('count' in values || typeof values.wait !== 'number' ? values : { ...values, count: values.wait });

/** Our own refusals carry a code we have words for; everything else says what the panel says. */
export function useTrouble() {
    const { t } = useWords();

    return (error: unknown): string => {
        const failed = error as { isAxiosError?: boolean; response?: { data?: { trouble?: string; values?: Values } } } | null;
        const data = failed?.response?.data;
        if (failed?.isAxiosError && !failed.response) return t('trouble.offline');
        return data?.trouble ? t(`trouble.${data.trouble}`, counted(data.values)) : httpErrorToHuman(error);
    };
}

export function Problem({ error, again }: { error: unknown; again?: () => void }) {
    const { t } = useWords();
    const words = useTrouble();

    return (
        <div className='market-problem' role='alert'>
            <p>{words(error)}</p>
            {again && (
                <Button size='small' isSecondary onClick={again}>
                    {t('again')}
                </Button>
            )}
        </div>
    );
}

export function Dot({ tone }: { tone: 'good' | 'busy' | 'bad' | 'off' }) {
    return <span className='market-dot' data-tone={tone} aria-hidden />;
}

/** A row of choices of which one is on. */
export function Segments<T extends string>({ label, value, options, onChange, className }: { label: string; value: T; options: { value: T; label: string }[]; onChange: (value: T) => void; className?: string }) {
    if (options.length < 2) return null;

    return (
        <div className={`market-segments ${className ?? ''}`} role='group' aria-label={label}>
            {options.map((option) => (
                <button key={option.value} type='button' className='market-segment' aria-pressed={option.value === value} onClick={() => onChange(option.value)}>
                    {option.label}
                </button>
            ))}
        </div>
    );
}

/** Numbers next to each other in one line of plain text: each keeps its own order, also between Arabic words. */
export const beside = (...parts: (string | number | null | undefined | false)[]) =>
    parts
        .filter(Boolean)
        .map((one) => `\u2068${one}\u2069`)
        .join(', ');

export function Out({ href, children, className }: { href: string; children: ReactNode; className?: string }) {
    return (
        <a className={`market-out ${className ?? ''}`} href={href} target='_blank' rel='noopener noreferrer nofollow'>
            {children}
            <NamedIcon name='external-link' size={13} aria-hidden />
        </a>
    );
}

export function Waiting({ rows = 6, tall = false }: { rows?: number; tall?: boolean }) {
    const { t } = useWords();

    return (
        <div className='market-waiting' role='status' aria-label={t('loading')} data-tall={tall}>
            {Array.from({ length: rows }, (_, at) => (
                <span key={at} />
            ))}
        </div>
    );
}

export function Nothing({ title, text, children }: { title: string; text?: string; children?: ReactNode }) {
    return (
        <div className='market-nothing'>
            <h3>{title}</h3>
            {text && <p>{text}</p>}
            {children && <div className='market-nothing-actions'>{children}</div>}
        </div>
    );
}

const known = new Set(['p', 'hr', 'br', 'strong', 'em', 'u', 's', 'code', 'pre', 'blockquote', 'ul', 'ol', 'li', 'thead', 'tbody', 'tr', 'th', 'td', 'details', 'summary', 'sub', 'sup', 'kbd', 'h3', 'h4', 'h5', 'h6', 'div']);

/** A picture an author shows. Nothing stands there until it is known whether it can be had. */
export function Shot({ src: from, alt }: { src: string; alt: string }) {
    const src = usePicture(from, 'wide');

    return src ? <img src={src} alt={alt} loading='lazy' decoding='async' onError={(event) => (event.currentTarget.hidden = true)} /> : null;
}

/** What an author wrote. Every element is made here, by name; nothing is put in as HTML. */
export function Text({ of }: { of: Rich[] }) {
    return (
        <div className='market-text' translate='no'>
            {of.map(draw)}
        </div>
    );
}

function draw(part: Rich, at: number): ReactNode {
    if (typeof part === 'string') return part;
    const inside = part.c?.map(draw);
    if (part.t === 'a') {
        return (
            <a key={at} href={part.a?.href} target='_blank' rel='noopener noreferrer nofollow'>
                {inside}
            </a>
        );
    }
    if (part.t === 'img') return <Shot key={at} src={part.a?.src ?? ''} alt={part.a?.alt ?? ''} />;
    if (part.t === 'table') {
        return (
            <div key={at} className='market-table'>
                <table>{inside}</table>
            </div>
        );
    }
    if (part.t === 'ol')
        return (
            <ol key={at} start={part.a?.start}>
                {inside}
            </ol>
        );
    if (!known.has(part.t)) return inside;
    const Part = part.t as 'p';

    return part.t === 'br' || part.t === 'hr' ? <Part key={at} /> : <Part key={at}>{inside}</Part>;
}
