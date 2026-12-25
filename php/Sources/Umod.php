<?php

declare(strict_types=1);

namespace Market\Sources;

use Market\Ask;
use Market\Setup;

/** Plugins for Rust with Oxide or Carbon: one text file each, and only the newest one. */
final class Umod implements Source
{
    private const string AT = 'https://umod.org/plugins';

    public function types(Setup $setup): array
    {
        return $setup->about()['game'] === 'rust' ? ['plugin'] : [];
    }

    public function sorts(): array
    {
        return ['downloads', 'updated', 'newest'];
    }

    public function filters(Setup $setup, string $type): array
    {
        return ['sorts' => $this->sorts(), 'tags' => []];
    }

    public function search(Setup $setup, string $type, array $want): array
    {
        $answer = Ask::json('umod', self::AT.'/search.json', [
            'query' => $want['q'], 'page' => $want['page'], 'sort' => ['updated' => 'latest_release_at', 'newest' => 'published_at'][$want['sort']] ?? 'downloads', 'sortdir' => 'desc', 'categories[0]' => 'rust',
        ], 15, keep: Sources::keep($want));

        return ['hits' => array_map(fn (array $one): array => $this->hit($one) + ['fits' => 'yes'], $answer['data'] ?? []), 'total' => (int) ($answer['total'] ?? 0), 'pages' => (int) ($answer['last_page'] ?? 1)];
    }

    public function project(string $id): array
    {
        $one = $this->one($id);

        return [...$this->hit($one), 'loaders' => [], 'body' => ['kind' => 'markdown', 'text' => (string) ($one['description'] ?? '')], 'licence' => ['name' => strtoupper((string) ($one['license'] ?? '')), 'link' => $one['license_url'] ?? null], 'links' => [], 'gallery' => []];
    }

    public function versions(string $id, Setup $setup, string $type, bool $fitting): array
    {
        $one = $this->one($id);
        $there = ($one['distribution'] ?? 'download') === 'download' && str_ends_with((string) $one['download_url'], '.cs');
        $number = (string) ($one['latest_release_version'] ?? '');

        return [[
            'source' => 'umod', 'project' => $id, 'id' => $number, 'number' => $number, 'name' => $number, 'date' => (string) ($one['latest_release_at_atom'] ?? ''), 'channel' => 'release',
            'games' => [], 'loaders' => [], 'downloads' => (int) ($one['downloads'] ?? 0), 'changes' => ['kind' => 'markdown', 'text' => ''], 'away' => $there ? null : (string) $one['url'],
            // The name of the file is the name of the class in it, so it has to stay as it is.
            'file' => $there ? ['name' => basename((string) $one['download_url']), 'size' => 0, 'url' => (string) $one['download_url'], 'sums' => array_filter(['sha1' => (string) ($one['latest_release_version_checksum'] ?? '')])] : null,
            'needs' => [],
        ]];
    }

    public function version(string $id, string $version, Setup $setup, string $type): array
    {
        return $this->versions($id, $setup, $type, false)[0];
    }

    private function one(string $id): array
    {
        return Ask::json('umod', self::AT.'/'.rawurlencode($id).'.json', minutes: 30);
    }

    private function hit(array $one): array
    {
        return [
            'source' => 'umod', 'id' => (string) $one['slug'], 'slug' => (string) $one['slug'], 'type' => 'plugin', 'title' => (string) $one['title'], 'text' => (string) ($one['description'] ?? ''),
            'icon' => ($one['icon_url'] ?? '') ?: null, 'author' => (string) ($one['author'] ?? ''), 'downloads' => (int) ($one['downloads'] ?? 0), 'updated' => (string) ($one['latest_release_at_atom'] ?? ''),
            'tags' => array_values(array_filter(explode(',', (string) ($one['tags_all'] ?? '')))), 'games' => [], 'away' => ($one['distribution'] ?? 'download') !== 'download', 'link' => (string) $one['url'],
        ];
    }
}
