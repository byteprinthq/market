<?php

declare(strict_types=1);

namespace Market\Sources;

use Market\Setup;
use Market\Trouble;
use Pterodactyl\Facades\Extensions;

/** The sources the owner has left on, and what the owner does not want to see. */
final class Sources
{
    public const array ALL = [
        'modrinth' => ['Modrinth', Modrinth::class], 'hangar' => ['Hangar', Hangar::class], 'spiget' => ['SpigotMC', Spiget::class],
        'curseforge' => ['CurseForge', CurseForge::class], 'umod' => ['uMod', Umod::class], 'thunderstore' => ['Thunderstore', Thunderstore::class],
    ];

    public static function on(string $name): bool
    {
        $settings = Extensions::settings('market');

        return $name === 'curseforge' ? (string) $settings->get('curseforge_key', '') !== '' : isset(self::ALL[$name]) && (bool) $settings->get($name, true);
    }

    public static function get(string $name): Source
    {
        if (! self::on($name)) {
            throw new Trouble('source');
        }

        return new (self::ALL[$name][1]);
    }

    /** The first page of a list is what everybody sees first: it is kept for a day. What somebody typed is not. @param array{q: string, page: int} $want @return int minutes */
    public static function keep(array $want): int
    {
        return $want['q'] === '' && $want['page'] === 1 ? 1440 : 60;
    }

    /** @return list<array{id: string, name: string, types: list<string>, sorts: list<string>}> */
    public static function for(Setup $setup): array
    {
        $found = [];
        foreach (self::ALL as $id => [$name, $class]) {
            $source = new $class;
            $types = self::on($id) ? $source->types($setup) : [];
            if ($types !== []) {
                $found[] = ['id' => $id, 'name' => $name, 'types' => $types, 'sorts' => $source->sorts()];
            }
        }

        return $found;
    }

    /**
     * Which sources have nothing in their lists here although they know the game, and why: software (their plugins are not said to run on it) or key
     * (the owner of the panel has not entered one). Said on the page, so nobody wonders.
     *
     * @return list<array{name: string, why: 'software'|'key'}>
     */
    public static function left(Setup $setup): array
    {
        $left = [];
        if ($setup->about()['game'] === 'minecraft' && $setup->software !== null && $setup->can('plugin')) {
            foreach (['hangar', 'spiget'] as $id) {
                if (self::on($id) && (new (self::ALL[$id][1]))->types($setup) === []) {
                    $left[] = ['name' => self::ALL[$id][0], 'why' => 'software'];
                }
            }
        }
        if ($setup->about()['game'] === 'minecraft' && ! self::on('curseforge')) {
            $left[] = ['name' => 'CurseForge', 'why' => 'key'];
        }

        return $left;
    }

    /** Is this one the owner has shut out? Written as a link, as source:name, or as the bare name. @param array{source: string, id: string, slug?: string, link?: string} $one */
    public static function blocked(array $one): bool
    {
        static $lists = [];
        $list = Extensions::settings('market')->get('blocked', []);
        $key = json_encode($list);
        $names = $lists[$key] ??= array_filter(array_map(function (mixed $line): string {
            $line = strtolower(trim((string) $line, " \t/"));

            return str_contains($line, '://') ? basename((string) parse_url($line, PHP_URL_PATH)) : $line;
        }, is_array($list) ? $list : []));
        foreach (array_filter([$one['id'] ?? '', $one['slug'] ?? '', basename((string) parse_url($one['link'] ?? '', PHP_URL_PATH))]) as $name) {
            $name = strtolower((string) $name);
            if (in_array($name, $names, true) || in_array($one['source'].':'.$name, $names, true)) {
                return true;
            }
        }

        return false;
    }
}
