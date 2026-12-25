/**
 * Tells when somebody is about to open a page of ours: the pointer rests on its link, a finger touches it, or the keyboard has reached it.
 * What the page needs can then be on its way before it is asked for.
 */
export function ahead(page: RegExp, fetch: () => void) {
    let rest: ReturnType<typeof setTimeout> | undefined;
    const link = (event: Event) => {
        const to = event.target instanceof Element ? event.target.closest('a[href]')?.getAttribute('href') : null;
        return !!to && page.test(to) && to !== window.location.pathname;
    };
    document.addEventListener('pointerover', (event) => {
        clearTimeout(rest);
        // Only passing by is no wish.
        if (event.pointerType === 'mouse' && link(event)) rest = setTimeout(fetch, 90);
    });
    document.addEventListener('pointerdown', (event) => link(event) && fetch());
    document.addEventListener('focusin', (event) => {
        if (link(event) && event.target instanceof Element && event.target.matches(':focus-visible')) fetch();
    });
}
