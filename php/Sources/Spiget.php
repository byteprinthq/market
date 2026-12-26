<?php

declare(strict_types=1);

namespace Market\Sources;

use Market\Ask;
use Market\Setup;
use Market\Trouble;

/** SpigotMC, read through Spiget. It has no checksums, only the newest file, and many of its entries are links to other places. */
final class Spiget implements Source
{
    private const string AT = 'https://api.spiget.org/v2';

    private const string FIELDS = 'id,name,tag,downloads,testedVersions,premium,external,updateDate,contributors,file,version';

    public function types(Setup $setup): array
    {
        return ($setup->about()['store'] ?? '') === 'spigot' || ($setup->about()['game'] === 'minecraft' && in_array('plugin', $setup->types(), true) && ! $setup->can('plugin')) ? ['plugin'] : [];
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
        $answer = Ask::full('spiget', self::AT.($want['q'] === '' ? '/resources/free' : '/search/resources/'.rawurlencode($want['q'])), [
            'size' => 20, 'page' => $want['page'], 'fields' => self::FIELDS, 'field' => $want['q'] === '' ? null : 'name',
            'sort' => ['updated' => '-updateDate', 'newest' => '-releaseDate'][$want['sort']] ?? '-downloads',
        ], 10, keep: Sources::keep($want));

        return [
            'hits' => array_map(fn (array $one): array => $this->hit($one) + ['fits' => $setup->fits(['games' => $one['testedVersions'] ?? [], 'loaders' => [], 'wide' => true], $type)], array_values(array_filter($answer['data'], fn (mixed $one): bool => is_array($one) && is_int($one['id'] ?? null)))),
            'total' => (int) $answer['headers']['total'], 'pages' => (int) $answer['headers']['pages'],
        ];
    }

    public function project(string $id): array
    {
        $one = $this->one($id);
        try {
            $author = Ask::json('spiget', self::AT."/resources/$id/author", ['fields' => 'id,name'], 1440)['name'] ?? '';
        } catch (Trouble) {
            $author = '';
        }

        return [
            ...$this->hit($one), 'author' => (string) $author, 'loaders' => [],
            'body' => ['kind' => 'html', 'text' => (string) base64_decode((string) ($one['description'] ?? ''), true)],
            'licence' => ['name' => '', 'link' => null], 'links' => array_filter(['source' => $one['sourceCodeLink'] ?? null]), 'gallery' => [],
        ];
    }

    public function versions(string $id, Setup $setup, string $type, bool $fitting): array
    {
        $one = $this->one($id);
        $newest = Ask::json('spiget', self::AT."/resources/$id/versions/latest", minutes: 15);
        $link = "https://www.spigotmc.org/resources/$id/";
        $file = $one['file'] ?? [];
        $away = match (true) {
            (bool) ($one['premium'] ?? false) => $link,
            (bool) ($one['external'] ?? false) => (string) ($file['externalUrl'] ?? $link),
            ($file['type'] ?? '') !== '.jar' => $link,
            default => null,
        };
        $size = (float) ($file['size'] ?? 0) * (['KB' => 1024, 'MB' => 1048576, 'GB' => 1073741824][$file['sizeUnit'] ?? ''] ?? 1);
        $number = (string) ($newest['name'] ?? '');
        $name = trim((string) preg_replace('/[^A-Za-z0-9._+-]+/', '-', (string) preg_replace('/[\[(|].*/u', '', (string) $one['name'])), '-.') ?: "spigot-$id";

        return [[
            'source' => 'spiget', 'project' => $id, 'id' => (string) ($newest['id'] ?? ''), 'number' => $number, 'name' => $number,
            'date' => gmdate('c', (int) ($newest['releaseDate'] ?? 0)), 'channel' => 'release', 'games' => $one['testedVersions'] ?? [], 'loaders' => [], 'wide' => true,
            'downloads' => (int) ($newest['downloads'] ?? 0), 'changes' => ['kind' => 'html', 'text' => ''], 'away' => $away,
            'file' => $away !== null ? null : ['name' => mb_substr($name, 0, 60).'-'.trim((string) preg_replace('/[^A-Za-z0-9._+-]+/', '-', $number), '-.').'.jar', 'size' => (int) $size, 'url' => self::AT."/resources/$id/download", 'sums' => []],
            'needs' => [],
        ]];
    }

    public function version(string $id, string $version, Setup $setup, string $type): array
    {
        return $this->versions($id, $setup, $type, false)[0];
    }

    private function one(string $id): array
    {
        if (! ctype_digit($id)) {
            throw new Trouble('gone', ['name' => 'SpigotMC']);
        }

        return Ask::json('spiget', self::AT."/resources/$id", minutes: 15);
    }

    private function hit(array $one): array
    {
        $one['id'] = (int) $one['id'];

        return [
            'source' => 'spiget', 'id' => (string) $one['id'], 'slug' => (string) $one['id'], 'type' => 'plugin', 'title' => (string) ($one['name'] ?? ''), 'text' => (string) ($one['tag'] ?? ''),
            'icon' => self::AT.'/resources/'.$one['id'].'/icon', 'author' => '', 'downloads' => (int) ($one['downloads'] ?? 0),
            'updated' => gmdate('c', (int) ($one['updateDate'] ?? 0)), 'tags' => [], 'games' => $one['testedVersions'] ?? [],
            'away' => ($one['external'] ?? false) || ($one['premium'] ?? false) || ! in_array($one['file']['type'] ?? '.jar', ['.jar'], true),
            'link' => 'https://www.spigotmc.org/resources/'.$one['id'].'/',
        ];
    }
}
