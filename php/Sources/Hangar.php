<?php

declare(strict_types=1);

namespace Market\Sources;

use Market\Ask;
use Market\Setup;
use Market\Trouble;

final class Hangar implements Source
{
    private const string AT = 'https://hangar.papermc.io/api/v1';

    public function types(Setup $setup): array
    {
        // Software that loads no plugins may look through those for Paper. One that does, but is unknown here, has none of its own.
        return isset($setup->about()['platform']) || ($setup->about()['game'] === 'minecraft' && in_array('plugin', $setup->types(), true) && ! $setup->can('plugin')) ? ['plugin'] : [];
    }

    public function sorts(): array
    {
        return ['relevance', 'downloads', 'updated', 'newest'];
    }

    public function filters(Setup $setup, string $type): array
    {
        return ['sorts' => $this->sorts(), 'tags' => ['admin_tools', 'chat', 'dev_tools', 'economy', 'gameplay', 'games', 'protection', 'role_playing', 'world_management', 'misc']];
    }

    public function search(Setup $setup, string $type, array $want): array
    {
        $platform = $setup->about()['platform'] ?? 'PAPER';
        $answer = Ask::json('hangar', self::AT.'/projects', [
            'q' => $want['q'], 'limit' => 20, 'offset' => ($want['page'] - 1) * 20, 'platform' => $platform, 'category' => $want['tag'], 'tag' => $setup->software === 'folia' ? 'SUPPORTS_FOLIA' : null,
            'version' => $want['fitting'] && $platform === 'PAPER' ? $setup->game : null,
            'sort' => ['relevance' => $want['q'] === '' ? '-downloads' : null, 'downloads' => '-downloads', 'updated' => '-updated', 'newest' => '-newest'][$want['sort']] ?? null,
        ], 5, keep: Sources::keep($want));
        $total = (int) ($answer['pagination']['count'] ?? 0);

        return ['hits' => array_map(fn (array $one): array => $this->hit($one, $platform) + ['fits' => $platform === 'PAPER' ? $setup->fits(['games' => $one['supportedPlatforms'][$platform] ?? [], 'loaders' => []], $type) : 'yes'], $answer['result'] ?? []), 'total' => $total, 'pages' => (int) ceil($total / 20)];
    }

    public function project(string $id): array
    {
        $one = Ask::json('hangar', self::AT.'/projects/'.rawurlencode($id), minutes: 15);
        $links = [];
        foreach ($one['settings']['links'] ?? [] as $group) {
            foreach ($group['links'] ?? [] as $link) {
                $name = ['source' => 'source', 'issues' => 'issues', 'wiki' => 'wiki', 'support' => 'chat'][strtolower((string) $link['name'])] ?? null;
                if ($name !== null) {
                    $links[$name] ??= $link['url'];
                }
            }
        }

        return [
            ...$this->hit($one, 'PAPER'),
            'games' => array_values(array_unique(array_merge(...array_values($one['supportedPlatforms'] ?? [[]])))),
            'loaders' => array_map(strtolower(...), array_keys($one['supportedPlatforms'] ?? [])),
            'body' => ['kind' => 'markdown', 'text' => $this->words($id)],
            'licence' => ['name' => (string) (($one['settings']['license']['name'] ?? '') ?: ($one['settings']['license']['type'] ?? '')), 'link' => $one['settings']['license']['url'] ?? null],
            'links' => $links, 'gallery' => [],
        ];
    }

    /** The first page of a project. Without it the rest is still worth showing. */
    private function words(string $id): string
    {
        try {
            return Ask::text('hangar', self::AT.'/pages/main/'.rawurlencode($id), 15);
        } catch (Trouble) {
            return '';
        }
    }

    public function versions(string $id, Setup $setup, string $type, bool $fitting): array
    {
        $platform = $setup->about()['platform'] ?? 'PAPER';
        $answer = Ask::json('hangar', self::AT.'/projects/'.rawurlencode($id).'/versions', [
            'limit' => 25, 'offset' => 0, 'platform' => $platform, 'platformVersion' => $fitting && $platform === 'PAPER' ? $setup->game : null,
        ], 10);

        return array_map(fn (array $one): array => $this->shape($one, $id, $platform), $answer['result'] ?? []);
    }

    public function version(string $id, string $version, Setup $setup, string $type): array
    {
        return $this->shape(Ask::json('hangar', self::AT.'/projects/'.rawurlencode($id).'/versions/'.rawurlencode($version), minutes: 60), $id, $setup->about()['platform'] ?? 'PAPER');
    }

    /** Which project a file belongs to, by its sha256. */
    public function known(string $sum, Setup $setup): ?array
    {
        try {
            $one = Ask::json('hangar', self::AT.'/versions/hash/'.$sum, minutes: 720);
        } catch (Trouble $trouble) {
            if ($trouble->why === 'gone') {
                return null;
            }
            throw $trouble;
        }
        $hit = isset($one['namespace']) ? $this->hit($one, 'PAPER') : null;
        $version = $hit === null ? null : array_find($this->versions($hit['id'], $setup, 'plugin', false), fn (array $version): bool => ($version['file']['sums']['sha256'] ?? '') === $sum);

        return $hit === null ? null : ['hit' => $hit, 'version' => $version];
    }

    private function hit(array $one, string $platform): array
    {
        $owner = (string) ($one['namespace']['owner'] ?? '');
        $slug = (string) ($one['namespace']['slug'] ?? '');

        return [
            'source' => 'hangar', 'id' => $slug, 'slug' => $slug, 'type' => 'plugin', 'title' => (string) ($one['name'] ?? $slug), 'text' => (string) ($one['description'] ?? ''),
            'icon' => $one['avatarUrl'] ?? null, 'author' => $owner, 'downloads' => (int) ($one['stats']['downloads'] ?? 0), 'updated' => (string) ($one['lastUpdated'] ?? ''),
            'tags' => [(string) ($one['category'] ?? 'misc')], 'games' => array_values($one['supportedPlatforms'][$platform] ?? []), 'away' => false,
            'link' => 'https://hangar.papermc.io/'.rawurlencode($owner).'/'.rawurlencode($slug),
        ];
    }

    private function shape(array $one, string $project, string $platform): array
    {
        $file = $one['downloads'][$platform] ?? null;
        $channel = strtolower((string) ($one['channel']['name'] ?? 'release'));

        return [
            'source' => 'hangar', 'project' => $project, 'id' => (string) $one['name'], 'number' => (string) $one['name'], 'name' => (string) $one['name'], 'date' => (string) ($one['createdAt'] ?? ''),
            'channel' => str_contains($channel, 'release') ? 'release' : (str_contains($channel, 'alpha') ? 'alpha' : 'beta'),
            'games' => $platform === 'PAPER' ? array_values($one['platformDependencies'][$platform] ?? []) : [], 'loaders' => array_map(strtolower(...), array_keys($one['downloads'] ?? [])),
            'downloads' => (int) ($one['stats']['totalDownloads'] ?? 0), 'changes' => ['kind' => 'markdown', 'text' => (string) ($one['description'] ?? '')],
            'away' => ($file['downloadUrl'] ?? null) === null ? ($file['externalUrl'] ?? 'https://hangar.papermc.io/') : null,
            'file' => ($file['downloadUrl'] ?? null) === null ? null : ['name' => (string) $file['fileInfo']['name'], 'size' => (int) $file['fileInfo']['sizeBytes'], 'url' => (string) $file['downloadUrl'], 'sums' => ['sha256' => (string) $file['fileInfo']['sha256Hash']]],
            'needs' => array_values(array_map(fn (array $need): array => [
                'source' => 'hangar', 'id' => ($need['projectId'] ?? null) === null ? null : (string) $need['name'], 'version' => null, 'title' => (string) $need['name'],
                'link' => $need['externalUrl'] ?? null, 'kind' => ($need['required'] ?? false) ? 'required' : 'optional',
            ], $one['pluginDependencies'][$platform] ?? [])),
        ];
    }
}
