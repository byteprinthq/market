<?php

declare(strict_types=1);

namespace Market\Sources;

use Market\Setup;

/**
 * A place things come from. Every source answers in the same words:
 *
 * Hit: source, id, slug, title, text, icon, author, downloads, updated, tags, games, link, away (only a link), fits
 * Project: a hit and also: body {kind: markdown|html, text}, licence {name, link}, links, type
 * Version: id, number, name, date, channel (release|beta|alpha), games, loaders, wide, downloads, changes, away, needs,
 *          file {name, size, url, sums} or null
 * Need: source, id, version, title, kind (required|optional|clash|inside), link
 */
interface Source
{
    /** @return list<string> kinds of things it has for this server */
    public function types(Setup $setup): array;

    /** The orders its lists can have, the usual one first. Known without asking it. @return list<string> */
    public function sorts(): array;

    /** @return array{sorts: list<string>, tags: list<string>} */
    public function filters(Setup $setup, string $type): array;

    /**
     * @param  array{q: string, sort: string, tag: string, fitting: bool, page: int}  $want
     * @return array{hits: list<array<string, mixed>>, total: int, pages: int}
     */
    public function search(Setup $setup, string $type, array $want): array;

    /** @return array<string, mixed> */
    public function project(string $id): array;

    /** Newest first. With $fitting only what this server can use. @return list<array<string, mixed>> */
    public function versions(string $id, Setup $setup, string $type, bool $fitting): array;

    /** @return array<string, mixed> */
    public function version(string $id, string $version, Setup $setup, string $type): array;
}
