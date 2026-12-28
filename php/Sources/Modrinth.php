<?php

declare(strict_types=1);

namespace Market\Sources;

use Market\Ask;
use Market\Setup;
use Market\Tags;
use Market\Trouble;

final class Modrinth implements Source
{
    private const string AT = 'https://api.modrinth.com/v2';

    public function types(Setup $setup): array
    {
        return $setup->about()['game'] === 'minecraft' || $setup->about()['game'] === 'proxy' ? $setup->types() : [];
    }

    public function sorts(): array
    {
        return ['relevance', 'downloads', 'followers', 'updated', 'newest'];
    }

    public function filters(Setup $setup, string $type): array
    {
        // Modrinth keeps the subjects of plugins and data packs in one list with those of mods.
        $group = in_array($type, ['plugin', 'datapack'], true) ? 'mod' : $type;
        $tags = array_filter(Ask::json('modrinth', self::AT.'/tag/category', minutes: 1440, keep: 10080), fn (array $tag): bool => $tag['project_type'] === $group && $tag['header'] === 'categories');

        return ['sorts' => $this->sorts(), 'tags' => array_values(array_column($tags, 'name'))];
    }

    public function search(Setup $setup, string $type, array $want): array
    {
        $facets = [["project_type:$type"]];
        $loaders = array_diff($setup->loadersFor($type), ['minecraft']);
        if (! $want['fitting']) {
            // Then the list is only narrowed down by what somebody picks. A pack brings its own game and loader.
            foreach (['categories' => $want['loader'] ?? '', 'versions' => $want['game'] ?? ''] as $facet => $value) {
                if ($value !== '') {
                    $facets[] = ["$facet:$value"];
                }
            }
        } elseif ($want['fitting']) {
            if ($loaders !== []) {
                $facets[] = array_values(array_map(fn (string $loader): string => "categories:$loader", $loaders));
            }
            if ($setup->game !== null && $setup->about()['game'] === 'minecraft') {
                $facets[] = ["versions:$setup->game"];
            }
        }
        if ($type === 'modpack' || $type === 'mod' && ! ($want['both'] ?? false)) {
            $facets[] = ['server_side:required', 'server_side:optional', 'server_side:unknown'];
        }
        if ($want['tag'] !== '') {
            $facets[] = ["categories:{$want['tag']}"];
        }
        $answer = Ask::json('modrinth', self::AT.'/search', [
            'query' => $want['q'], 'limit' => 20, 'offset' => ($want['page'] - 1) * 20, 'index' => $want['sort'] === 'followers' ? 'follows' : $want['sort'],
            'facets' => json_encode($facets, JSON_UNESCAPED_SLASHES),
        ], 5, keep: Sources::keep($want));

        return [
            'hits' => array_map(fn (array $one): array => $this->hit($one, $type) + ['fits' => $setup->fits(['games' => $one['versions'] ?? [], 'loaders' => $type === 'resourcepack' ? [] : ($one['categories'] ?? [])], $type)], $answer['hits'] ?? []),
            'total' => (int) ($answer['total_hits'] ?? 0),
            'pages' => (int) ceil(min(10000, (int) ($answer['total_hits'] ?? 0)) / 20),
        ];
    }

    public function project(string $id): array
    {
        $one = Ask::json('modrinth', self::AT.'/project/'.rawurlencode($id), minutes: 15);
        $people = Ask::json('modrinth', self::AT.'/project/'.rawurlencode($id).'/members', minutes: 60);
        $owner = array_find($people, fn (array $person): bool => ($person['role'] ?? '') === 'Owner') ?? $people[0] ?? null;
        $type = ($one['project_type'] ?? 'mod') === 'mod' && array_intersect($one['loaders'] ?? [], ['paper', 'spigot', 'bukkit', 'folia', 'purpur', 'velocity', 'waterfall', 'bungeecord', 'sponge']) ? 'plugin' : ($one['project_type'] ?? 'mod');

        return [
            ...$this->hit($one + ['author' => $owner['user']['username'] ?? '', 'project_id' => $one['id'], 'date_modified' => $one['updated'] ?? '', 'versions' => $one['game_versions'] ?? []], $type),
            'loaders' => $one['loaders'] ?? [], 'players' => $type === 'mod' && self::players($one),
            'body' => ['kind' => 'markdown', 'text' => (string) ($one['body'] ?? '')],
            'licence' => ['name' => ($one['license']['name'] ?? '') ?: ($one['license']['id'] ?? ''), 'link' => $one['license']['url'] ?? null],
            'links' => array_filter(['source' => $one['source_url'] ?? null, 'issues' => $one['issues_url'] ?? null, 'wiki' => $one['wiki_url'] ?? null]),
            'gallery' => array_values(array_slice(array_map(fn (array $shot): array => ['url' => $shot['url'], 'title' => (string) ($shot['title'] ?? '')], $one['gallery'] ?? []), 0, 8)),
        ];
    }

    public function versions(string $id, Setup $setup, string $type, bool $fitting): array
    {
        $only = $fitting ? [
            'loaders' => json_encode($type === 'modpack' && $setup->loadersFor($type) === [] ? null : $setup->loadersFor($type)),
            'game_versions' => $setup->game === null || $setup->about()['game'] !== 'minecraft' ? null : json_encode([$setup->game]),
        ] : [];
        $all = Ask::json('modrinth', self::AT.'/project/'.rawurlencode($id).'/version', array_filter($only, fn (?string $one): bool => $one !== null && $one !== 'null') + ['include_changelog' => 'false'], 10);

        return array_map($this->shape(...), array_values(array_filter($all, is_array(...))));
    }

    /** What a project has for one loader and one game version, whatever this server is. @return list<array<string, mixed>> */
    public function only(string $id, string $loader, string $game): array
    {
        $all = Ask::json('modrinth', self::AT.'/project/'.rawurlencode($id).'/version', ['loaders' => json_encode([$loader]), 'game_versions' => json_encode([$game]), 'include_changelog' => 'false'], 30, keep: 1440);

        return array_map($this->shape(...), array_slice(array_values(array_filter($all, is_array(...))), 0, 60));
    }

    public function version(string $id, string $version, Setup $setup, string $type): array
    {
        $one = Ask::json('modrinth', self::AT.'/version/'.rawurlencode($version), minutes: 60);
        if ($id !== '' && ! in_array($id, [$one['project_id'] ?? '', ''], true) && ($this->project($id)['id'] ?? '') !== ($one['project_id'] ?? null)) {
            throw new Trouble('gone', ['name' => 'Modrinth']);
        }

        return $this->shape($one);
    }

    /** @param list<string> $sums sha1 @return array<string, array<string, mixed>> what belongs to which checksum */
    public function known(array $sums): array
    {
        $found = [];
        foreach (array_chunk($sums, 200) as $some) {
            $found += array_map($this->shape(...), Ask::json('modrinth', self::AT.'/version_files', minutes: 60, post: ['hashes' => $some, 'algorithm' => 'sha1']));
        }

        return $found;
    }

    /** The newest release for this server, by the checksum of what is there now. @return array<string, array<string, mixed>> */
    public function newer(array $sums, Setup $setup, string $type): array
    {
        $found = [];
        foreach (array_chunk($sums, 200) as $some) {
            $want = ['hashes' => $some, 'algorithm' => 'sha1', 'loaders' => $setup->loadersFor($type), 'version_types' => ['release']];
            if ($setup->game !== null && $setup->about()['game'] === 'minecraft') {
                $want['game_versions'] = [$setup->game];
            }
            $found += array_map($this->shape(...), Ask::json('modrinth', self::AT.'/version_files/update', minutes: 15, post: $want));
        }

        return $found;
    }

    /** @param list<string> $ids @return array<string, array<string, mixed>> hits by project number */
    public function projects(array $ids): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), 100) as $some) {
            foreach (Ask::json('modrinth', self::AT.'/projects', ['ids' => json_encode($some)], 60) as $one) {
                $found[$one['id']] = $this->hit($one + ['project_id' => $one['id'], 'author' => ''], $one['project_type'] ?? 'mod') + ['players' => self::players($one)];
            }
        }

        return $found;
    }

    private static function players(array $one): bool
    {
        return Tags::players('modrinth', (string) ($one['slug'] ?? ''), (string) ($one['server_side'] ?? ''));
    }

    /** @return list<string> releases of the game, newest first */
    public static function games(): array
    {
        $all = Ask::json('modrinth', self::AT.'/tag/game_version', minutes: 720);

        return array_values(array_column(array_filter($all, fn (array $one): bool => ($one['version_type'] ?? '') === 'release'), 'version'));
    }

    private function hit(array $one, string $type): array
    {
        return [
            'source' => 'modrinth', 'id' => (string) $one['project_id'], 'slug' => (string) ($one['slug'] ?? ''), 'type' => $type,
            'title' => (string) ($one['title'] ?? ''), 'text' => (string) ($one['description'] ?? ''), 'icon' => $one['icon_url'] ?? null,
            'author' => (string) (($one['organization'] ?? null) && ! preg_match('/^[A-Za-z0-9]{8}$/', $one['organization']) ? $one['organization'] : ($one['author'] ?? '')),
            'downloads' => (int) ($one['downloads'] ?? 0), 'updated' => (string) ($one['date_modified'] ?? $one['updated'] ?? ''),
            'tags' => array_values(array_diff($one['display_categories'] ?? $one['categories'] ?? [], ['paper', 'spigot', 'bukkit', 'folia', 'purpur', 'velocity', 'waterfall', 'bungeecord', 'sponge', 'fabric', 'forge', 'neoforge', 'quilt', 'datapack', 'minecraft', 'mrpack', 'liteloader', 'rift', 'modloader', 'babric', 'legacy-fabric', 'nilloader', 'ornithe'])),
            'games' => array_values($one['versions'] ?? $one['game_versions'] ?? []), 'away' => false,
            'link' => "https://modrinth.com/$type/".rawurlencode((string) ($one['slug'] ?? $one['project_id'])),
        ];
    }

    private function shape(array $one): array
    {
        $file = array_find($one['files'] ?? [], fn (array $file): bool => (bool) ($file['primary'] ?? false)) ?? $one['files'][0] ?? null;

        return [
            'source' => 'modrinth', 'project' => (string) ($one['project_id'] ?? ''), 'id' => (string) ($one['id'] ?? ''),
            'number' => (string) ($one['version_number'] ?? ''), 'name' => (string) ($one['name'] ?? ''), 'date' => (string) ($one['date_published'] ?? ''),
            'channel' => (string) ($one['version_type'] ?? 'release'), 'games' => array_values($one['game_versions'] ?? []), 'loaders' => array_values($one['loaders'] ?? []),
            'downloads' => (int) ($one['downloads'] ?? 0), 'changes' => ['kind' => 'markdown', 'text' => (string) ($one['changelog'] ?? '')], 'away' => null,
            'file' => $file === null ? null : ['name' => (string) $file['filename'], 'size' => (int) ($file['size'] ?? 0), 'url' => (string) $file['url'], 'sums' => array_intersect_key($file['hashes'] ?? [], ['sha1' => 1, 'sha512' => 1])],
            'needs' => array_values(array_map(fn (array $need): array => [
                'source' => 'modrinth', 'id' => $need['project_id'] ?? null, 'version' => $need['version_id'] ?? null, 'title' => (string) ($need['file_name'] ?? ''), 'link' => null,
                'kind' => ['required' => 'required', 'incompatible' => 'clash', 'embedded' => 'inside'][$need['dependency_type'] ?? ''] ?? 'optional',
            ], $one['dependencies'] ?? [])),
        ];
    }
}
