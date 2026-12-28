<?php

declare(strict_types=1);

namespace Market\Sources;

use Market\Ask;
use Market\Names;
use Market\Pack;
use Market\Setup;
use Market\Shelf;
use Market\Tags;
use Market\Trouble;
use Pterodactyl\Facades\Extensions;

/** Only there when the owner has entered a key of their own. Projects that do not allow other programs stay links. */
final class CurseForge implements Source
{
    private const string AT = 'https://api.curseforge.com/v1';

    private const array SECTIONS = ['plugin' => 5, 'mod' => 6, 'modpack' => 4471, 'resourcepack' => 12, 'datapack' => 6945];

    private const array LOADERS = ['forge' => 1, 'fabric' => 4, 'quilt' => 5, 'neoforge' => 6];

    private const array NEEDS = [1 => 'inside', 2 => 'optional', 3 => 'required', 4 => 'optional', 5 => 'clash', 6 => 'inside'];

    public function types(Setup $setup): array
    {
        $store = $setup->about()['store'] ?? '';

        return $setup->about()['game'] !== 'minecraft' ? [] : array_values(array_filter($setup->types(), fn (string $type): bool => match ($type) {
            'plugin' => $store === 'spigot' || ! $setup->can('plugin'), default => true,
        }));
    }

    public function sorts(): array
    {
        return ['relevance', 'downloads', 'updated', 'newest'];
    }

    public function filters(Setup $setup, string $type): array
    {
        return ['sorts' => $this->sorts(), 'tags' => []];
    }

    public function search(Setup $setup, string $type, array $want): array
    {
        $answer = $this->ask('/mods/search', [
            'gameId' => 432, 'classId' => self::SECTIONS[$type] ?? 6, 'searchFilter' => $want['q'], 'pageSize' => 20, 'index' => ($want['page'] - 1) * 20, 'sortOrder' => 'desc',
            'sortField' => ['downloads' => 6, 'updated' => 3, 'newest' => 11][$want['sort']] ?? 2,
            'gameVersion' => $want['fitting'] ? $setup->game : ($want['game'] ?? ''),
            'modLoaderType' => $want['fitting'] ? ($type === 'mod' ? $this->loader($setup) : null) : self::LOADERS[$want['loader'] ?? ''] ?? null,
        ], 5, Sources::keep($want));
        $total = (int) ($answer['pagination']['totalCount'] ?? 0);

        return ['hits' => array_map(fn (array $one): array => $this->hit($one, $type) + ['fits' => $want['fitting'] ? 'yes' : 'unknown'], $answer['data'] ?? []), 'total' => $total, 'pages' => (int) ceil(min(10000, $total) / 20)];
    }

    public function project(string $id): array
    {
        $one = $this->ask('/mods/'.$this->number($id), minutes: 15)['data'];

        return [
            ...$this->hit($one, array_search($one['classId'] ?? 6, self::SECTIONS, true) ?: 'mod'), 'loaders' => [], 'players' => Tags::players('curseforge', $id, ''),
            'body' => ['kind' => 'html', 'text' => (string) ($this->ask("/mods/$id/description", minutes: 60)['data'] ?? '')],
            'licence' => ['name' => '', 'link' => $one['links']['websiteUrl'] ?? null],
            'links' => array_filter(['source' => $one['links']['sourceUrl'] ?? null, 'issues' => $one['links']['issuesUrl'] ?? null, 'wiki' => $one['links']['wikiUrl'] ?? null]),
            'gallery' => array_map(fn (array $shot): array => ['url' => $shot['url'], 'title' => (string) ($shot['title'] ?? '')], array_slice($one['screenshots'] ?? [], 0, 8)),
        ];
    }

    public function versions(string $id, Setup $setup, string $type, bool $fitting): array
    {
        $files = $this->ask('/mods/'.$this->number($id).'/files', ['pageSize' => 50, 'gameVersion' => $fitting ? $setup->game : null, 'modLoaderType' => $fitting && $type === 'mod' ? $this->loader($setup) : null])['data'] ?? [];
        usort($files, fn (array $a, array $b): int => strcmp((string) $b['fileDate'], (string) $a['fileDate']));

        return array_map($this->shape(...), $files);
    }

    public function version(string $id, string $version, Setup $setup, string $type): array
    {
        $one = $this->shape($this->ask('/mods/'.$this->number($id).'/files/'.$this->number($version), minutes: 60)['data']);
        $one['changes']['text'] = (string) ($this->ask("/mods/$id/files/$version/changelog", minutes: 720)['data'] ?? '');

        return $one;
    }

    /** The pack for servers that belongs to a file, when its makers offer one. @return array{url: string, size: int, sums: array<string, string>}|null */
    public function side(string $id, string $version): ?array
    {
        $number = (int) ($this->ask('/mods/'.$this->number($id).'/files/'.$this->number($version), minutes: 60)['data']['serverPackFileId'] ?? 0);

        return $number > 0 ? $this->shape($this->ask("/mods/$id/files/$number", minutes: 60)['data'])['file'] : null;
    }

    /**
     * What the numbers in a pack stand for.
     *
     * @param  array<int, int>  $want  project by file
     * @return array{list<array<string, mixed>>, list<string>, list<array{name: string, link: string}>, array<string, array{title: string, link: ?string}>}
     */
    public function inPack(array $want): array
    {
        $files = $skipped = $byhand = $mods = $about = [];
        foreach (array_chunk(array_values(array_unique($want)), 500) as $some) {
            foreach ($this->ask('/mods', minutes: 60, post: ['modIds' => $some])['data'] ?? [] as $one) {
                $about[(int) $one['id']] = $one;
                $hit = $this->hit($one, 'mod');
                if (Sources::blocked($hit)) {
                    throw new Trouble('blocked', ['name' => $hit['title']]);
                }
                $mods[$hit['id']] = ['title' => $hit['title'], 'link' => $hit['link']];
            }
        }
        $seen = [];
        foreach (array_chunk(array_keys($want), 500) as $some) {
            foreach ($this->ask('/mods/files', minutes: 60, post: ['fileIds' => $some])['data'] ?? [] as $one) {
                $seen[(int) $one['id']] = true;
                $project = (int) $one['modId'];
                $file = $this->shape($one)['file'];
                $name = (string) ($one['fileName'] ?? '');
                $sides = array_intersect(['Client', 'Server'], $one['gameVersions'] ?? []);
                // Resource packs and shaders do nothing on a server.
                if ((int) ($about[$project]['classId'] ?? 6) !== 6 || array_values($sides) === ['Client']) {
                    $skipped[] = $name;
                } elseif ($file === null) {
                    $byhand[] = ['name' => $name, 'link' => rtrim((string) ($about[$project]['links']['websiteUrl'] ?? "https://www.curseforge.com/projects/$project"), '/').'/files/'.(int) $one['id']];
                } elseif (! Names::isPath("mods/$name") || str_contains($name, '/')) {
                    throw new Trouble('pack_path', ['name' => mb_substr($name, 0, 100)]);
                } elseif ($file['sums'] === [] || ! in_array(strtolower((string) parse_url($file['url'], PHP_URL_HOST)), Pack::CURSE, true)) {
                    throw new Trouble('pack_source', ['name' => $name]);
                } elseif ($file['size'] > Shelf::limit()) {
                    throw new Trouble('large', ['name' => $name]);
                } else {
                    $files[] = ['path' => "mods/$name", 'url' => $file['url'], 'size' => $file['size'], 'sums' => $file['sums'], 'project' => (string) $project, 'players' => Tags::players('curseforge', (string) $project, '')];
                }
            }
        }
        // A file nobody knows any more must not be missing in silence.
        foreach (array_diff_key($want, $seen) as $file => $project) {
            $byhand[] = ['name' => $mods[(string) $project]['title'] ?? "$project", 'link' => "https://www.curseforge.com/projects/$project"];
        }

        return [$files, $skipped, $byhand, $mods];
    }

    private function loader(Setup $setup): ?int
    {
        return $setup->can('mod') ? self::LOADERS[$setup->software === 'mohist' ? 'forge' : $setup->software] ?? null : null;
    }

    private function number(string $id): string
    {
        return ctype_digit($id) ? $id : throw new Trouble('gone', ['name' => 'CurseForge']);
    }

    private function ask(string $path, array $query = [], int $minutes = 10, int $keep = 60, ?array $post = null): array
    {
        return Ask::json('curseforge', self::AT.$path, $query, $minutes, ['x-api-key' => (string) Extensions::settings('market')->get('curseforge_key', '')], $post, keep: $keep);
    }

    private function hit(array $one, string $type): array
    {
        return [
            'source' => 'curseforge', 'id' => (string) $one['id'], 'slug' => (string) ($one['slug'] ?? ''), 'type' => $type, 'title' => (string) $one['name'], 'text' => (string) ($one['summary'] ?? ''),
            'icon' => $one['logo']['thumbnailUrl'] ?? null, 'author' => (string) ($one['authors'][0]['name'] ?? ''), 'downloads' => (int) ($one['downloadCount'] ?? 0), 'updated' => (string) ($one['dateModified'] ?? ''),
            'tags' => array_slice(array_column($one['categories'] ?? [], 'name'), 0, 4), 'games' => array_values(array_unique(array_column($one['latestFilesIndexes'] ?? [], 'gameVersion'))),
            'away' => ($one['allowModDistribution'] ?? true) === false, 'link' => (string) ($one['links']['websiteUrl'] ?? 'https://www.curseforge.com/'),
        ];
    }

    private function shape(array $one): array
    {
        $names = $one['gameVersions'] ?? [];
        $sums = array_column($one['hashes'] ?? [], 'value', 'algo');

        return [
            'source' => 'curseforge', 'project' => (string) $one['modId'], 'id' => (string) $one['id'], 'number' => (string) $one['displayName'], 'name' => (string) $one['displayName'], 'date' => (string) $one['fileDate'],
            'channel' => [1 => 'release', 2 => 'beta', 3 => 'alpha'][$one['releaseType'] ?? 1] ?? 'release', 'games' => array_values(preg_grep('/^\d+\.\d+(\.\d+)?$/', $names) ?: []),
            'loaders' => array_values(array_intersect(array_map(strtolower(...), $names), array_keys(self::LOADERS))), 'downloads' => (int) ($one['downloadCount'] ?? 0),
            'changes' => ['kind' => 'html', 'text' => ''], 'away' => ($one['downloadUrl'] ?? null) === null ? 'https://www.curseforge.com/projects/'.(int) $one['modId'] : null,
            'file' => ($one['downloadUrl'] ?? null) === null ? null : ['name' => (string) $one['fileName'], 'size' => (int) $one['fileLength'], 'url' => (string) $one['downloadUrl'], 'sums' => isset($sums[1]) ? ['sha1' => strtolower((string) $sums[1])] : []],
            'needs' => array_values(array_map(fn (array $need): array => ['source' => 'curseforge', 'id' => (string) $need['modId'], 'version' => null, 'title' => '', 'link' => null, 'kind' => self::NEEDS[$need['relationType']] ?? 'optional'], $one['dependencies'] ?? [])),
        ];
    }
}
