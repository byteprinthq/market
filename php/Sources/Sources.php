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

    /** @return list<array{id: string, name: string, types: list<string>}> */
    public static function for(Setup $setup): array
    {
        $found = [];
        foreach (self::ALL as $id => [$name, $class]) {
            $types = self::on($id) ? (new $class)->types($setup) : [];
            if ($types !== []) {
                $found[] = ['id' => $id, 'name' => $name, 'types' => $types];
            }
        }

        return $found;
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
