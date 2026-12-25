<?php

declare(strict_types=1);

namespace Market\Sources;

use Market\Ask;
use Market\Setup;
use Market\Trouble;

/** Mods for Valheim with BepInEx: zip files that get a folder of their own. Thunderstore names no checksums. */
final class Thunderstore implements Source
{
    private const string AT = 'https://thunderstore.io/api';

    public function types(Setup $setup): array
    {
        return $setup->about()['game'] === 'valheim' ? ['mod'] : [];
    }

    /** Programs for the computer of a player, listed there as if they were mods. */
    private const array PROGRAMS = ['ebkr-r2modman', 'Kesomannen-GaleModManager'];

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
        $answer = Ask::json('thunderstore', self::AT.'/cyberstorm/listing/valheim/', ['q' => $want['q'], 'page' => $want['page'], 'ordering' => ['updated' => 'last-updated', 'newest' => 'newest'][$want['sort']] ?? 'most-downloaded'], 10, keep: Sources::keep($want));

        return [
            'hits' => array_values(array_map(fn (array $one): array => $this->hit($one['namespace'], $one['name'], [
                'text' => (string) $one['description'], 'icon' => $one['icon_url'], 'downloads' => (int) $one['download_count'], 'updated' => (string) $one['last_updated'], 'tags' => array_slice(array_column($one['categories'] ?? [], 'name'), 0, 4),
            ]) + ['fits' => 'yes'], array_filter($answer['results'] ?? [], fn (mixed $one): bool => is_array($one) && preg_match('/^\w+$/D', (string) ($one['namespace'] ?? '')) === 1 && preg_match('/^\w+$/D', (string) ($one['name'] ?? '')) === 1 && ! str_starts_with((string) $one['name'], 'BepInExPack') && ! in_array("{$one['namespace']}-{$one['name']}", self::PROGRAMS, true) && ! ($one['is_nsfw'] ?? false)))),
            'total' => (int) ($answer['count'] ?? 0), 'pages' => (int) ceil(($answer['count'] ?? 0) / 20),
        ];
    }

    public function project(string $id): array
    {
        [$owner, $name] = $this->parts($id);
        $one = Ask::json('thunderstore', self::AT."/cyberstorm/listing/valheim/$owner/$name/", minutes: 15);
        try {
            $newest = $this->number($one['latest_version_number'] ?? '');
            $text = (string) (Ask::json('thunderstore', self::AT."/experimental/package/$owner/$name/$newest/readme/", minutes: 60)['markdown'] ?? '');
        } catch (Trouble) {
            $text = '';
        }

        return [
            ...$this->hit($owner, $name, ['text' => (string) $one['description'], 'icon' => $one['icon_url'] ?? null, 'downloads' => (int) ($one['download_count'] ?? 0), 'updated' => (string) ($one['last_updated'] ?? $one['version_created'] ?? ''), 'tags' => array_slice(array_column($one['categories'] ?? [], 'name'), 0, 6)]),
            'loaders' => [], 'body' => ['kind' => 'markdown', 'text' => $text], 'licence' => ['name' => '', 'link' => null], 'links' => array_filter(['source' => ($one['website_url'] ?? '') ?: null]), 'gallery' => [],
        ];
    }

    public function versions(string $id, Setup $setup, string $type, bool $fitting): array
    {
        [$owner, $name] = $this->parts($id);
        $all = Ask::json('thunderstore', self::AT."/cyberstorm/package/$owner/$name/versions/", minutes: 15);
        // Only versions with a plain number: it becomes part of an address.
        $all = array_values(array_filter($all, fn (mixed $one): bool => is_array($one) && preg_match('/^\d{1,9}(\.\d{1,9}){2}$/D', (string) ($one['version_number'] ?? '')) === 1));
        usort($all, fn (array $a, array $b): int => strcmp((string) $b['datetime_created'], (string) $a['datetime_created']));

        return array_map(fn (array $one): array => $this->shape($id, (string) $one['version_number'], (string) $one['datetime_created'], (int) $one['download_count'], null), array_slice($all, 0, $fitting ? 1 : 50));
    }

    public function version(string $id, string $version, Setup $setup, string $type): array
    {
        [$owner, $name] = $this->parts($id);
        $version = $this->number($version);
        $one = Ask::json('thunderstore', self::AT."/experimental/package/$owner/$name/$version/", minutes: 720);

        return $this->shape($id, $version, (string) $one['date_created'], (int) $one['downloads'], $one['dependencies'] ?? []);
    }

    /** Its answers are not trusted either: what goes into an address is a version and nothing else. */
    private function number(mixed $version): string
    {
        return is_string($version) && preg_match('/^\d{1,9}\.\d{1,9}\.\d{1,9}$/D', $version) ? $version : throw new Trouble('gone', ['name' => 'Thunderstore']);
    }

    /** @return array{string, string} */
    private function parts(string $id): array
    {
        return preg_match('/^([A-Za-z0-9_]+)-([A-Za-z0-9_]+)$/D', $id, $part) ? [$part[1], $part[2]] : throw new Trouble('gone', ['name' => 'Thunderstore']);
    }

    private function hit(string $owner, string $name, array $more): array
    {
        return ['source' => 'thunderstore', 'id' => "$owner-$name", 'slug' => "$owner-$name", 'type' => 'mod', 'title' => str_replace('_', ' ', $name), 'author' => $owner, 'games' => [], 'away' => false, 'link' => "https://thunderstore.io/c/valheim/p/$owner/$name/"] + $more;
    }

    private function shape(string $id, string $number, string $date, int $downloads, ?array $needs): array
    {
        [$owner, $name] = $this->parts($id);
        $number = $this->number($number);

        return [
            'source' => 'thunderstore', 'project' => $id, 'id' => $number, 'number' => $number, 'name' => $number, 'date' => $date, 'channel' => 'release', 'games' => [], 'loaders' => [], 'downloads' => $downloads,
            'changes' => ['kind' => 'markdown', 'text' => ''], 'away' => null,
            // Not one file but a zip: it is unpacked into a folder with this name.
            'file' => ['name' => $id, 'size' => 0, 'url' => "https://thunderstore.io/package/download/$owner/$name/$number/", 'sums' => [], 'unpack' => true],
            // Its lists name the oldest version that will do; Market takes the newest one.
            'needs' => array_values(array_map(function (string $need): array {
                $project = implode('-', array_slice(explode('-', $need), 0, 2));

                return str_contains($need, 'BepInExPack')
                    ? ['source' => 'thunderstore', 'id' => null, 'version' => null, 'title' => 'BepInEx', 'kind' => 'required', 'link' => 'https://thunderstore.io/c/valheim/p/denikson/BepInExPack_Valheim/']
                    : ['source' => 'thunderstore', 'id' => $project, 'version' => null, 'title' => $project, 'kind' => 'required', 'link' => null];
            }, $needs ?? [])),
        ];
    }
}
