<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Extensions;

/**
 * Which mods only belong on the player's computer. Their makers say it themselves on Modrinth, but some say it wrong: for those there is a public
 * list that corrects them (Bad Mod Tags, MIT licence, https://github.com/pyrohost/bad-mod-tags). Kept for a day. Without it everything goes on.
 */
final class Tags
{
    private const string AT = 'https://pyrohost.github.io/bad-mod-tags/api/v1/mods.json';

    private const int MOST = 5000;

    /** @var array{modrinth: array<string, bool>, curseforge: array<string, bool>}|null */
    private static ?array $list = null;

    /** Is this mod of no use on a server? The list goes before what the maker says. */
    public static function players(string $source, string $project, string $said): bool
    {
        return self::list()[$source][strtolower($project)] ?? $said === 'unsupported';
    }

    /** @return array{modrinth: array<string, bool>, curseforge: array<string, bool>} true: only for players */
    private static function list(): array
    {
        if (self::$list !== null) {
            return self::$list;
        }
        $none = ['modrinth' => [], 'curseforge' => []];
        if (! Extensions::settings('market')->get('tags', true) || Cache::has('market:tags:away')) {
            return $none;
        }
        try {
            return self::$list = self::read(Ask::json('pyrohost', self::AT, minutes: 1440, keep: 20160));
        } catch (Trouble) {
            // Not asked again with every page.
            Cache::put('market:tags:away', true, 1800);

            return $none;
        }
    }

    /** @return array{modrinth: array<string, bool>, curseforge: array<string, bool>} */
    public static function read(array $said): array
    {
        $found = ['modrinth' => [], 'curseforge' => []];
        foreach (array_slice(is_array($said['mods'] ?? null) ? $said['mods'] : [], 0, self::MOST) as $one) {
            $server = is_array($one) && is_array($one['correct_tags'] ?? null) ? $one['correct_tags']['server'] ?? null : null;
            if (! in_array($server, ['unsupported', 'optional', 'required'], true)) {
                continue;
            }
            is_string($one['modrinth_id'] ?? null) && $found['modrinth'][strtolower($one['modrinth_id'])] = $server === 'unsupported';
            is_int($one['curseforge_id'] ?? null) && $found['curseforge'][(string) $one['curseforge_id']] = $server === 'unsupported';
        }

        return $found;
    }

    public static function forget(): void
    {
        self::$list = null;
    }
}
