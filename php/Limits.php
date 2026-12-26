<?php

declare(strict_types=1);

namespace Market;

use Pterodactyl\Models\Server;

/** What the extension Plans allows Market on a server. Without Plans: everything, and the sizes of the settings. */
final class Limits
{
    public const array KINDS = ['plugin', 'mod', 'modpack', 'datapack', 'resourcepack', 'addon', 'crossplay'];

    /** @return list<string> */
    public static function kinds(Server $server): array
    {
        return (array) Allowed::limit($server, 'kinds', self::KINDS);
    }

    /** @return list<string> */
    public static function sources(Server $server): array
    {
        return (array) Allowed::limit($server, 'sources', array_keys(Sources\Sources::ALL));
    }

    /** The plan's own largest file in MB; 0 is none. */
    public static function mb(Server $server): int
    {
        return (int) Allowed::limit($server, 'size', 0);
    }

    /** The largest file in bytes for this server: the setting, or less when the plan says so. */
    public static function bytes(Server $server): int
    {
        $mb = self::mb($server);

        return $mb > 0 ? min($mb * 1024 * 1024, Shelf::limit()) : Shelf::limit();
    }

    /** Refuses what the plan of this server does not allow to be looked for or installed. */
    public static function check(Server $server, string $source, string $type): void
    {
        if (! in_array($type, self::kinds($server), true)) {
            throw new Trouble('closed_kind', status: 403);
        }
        if (! in_array($source, self::sources($server), true)) {
            throw new Trouble('closed_source', status: 403);
        }
    }

    /** Something that comes from no source of a list: add-ons of the person, and crossplay. */
    public static function kind(Server $server, string $kind): void
    {
        if (! in_array($kind, self::kinds($server), true)) {
            throw new Trouble('closed_kind', status: 403);
        }
    }

    public static function size(Server $server, int $bytes, string $name): void
    {
        $mb = self::mb($server);
        if ($mb > 0 && $bytes > $mb * 1024 * 1024) {
            throw new Trouble('too_big', ['name' => $name, 'mb' => $mb]);
        }
    }

    /**
     * The sources and kinds of the page: only what is allowed, and no source that would have nothing left.
     *
     * @param  list<array{id: string, name: string, types: list<string>}>  $sources
     * @return list<array{id: string, name: string, types: list<string>}>
     */
    public static function offered(Server $server, array $sources): array
    {
        [$allowed, $kinds] = [self::sources($server), self::kinds($server)];
        $found = [];
        foreach ($sources as $one) {
            $types = array_values(array_intersect($one['types'], $kinds));
            if ($types !== [] && in_array($one['id'], $allowed, true)) {
                $one['types'] = $types;
                $found[] = $one;
            }
        }

        return $found;
    }
}
