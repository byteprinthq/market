declare module 'virtual:words' {
    const words: Record<string, () => Promise<import('./words').Texts>>;
    export default words;
}
