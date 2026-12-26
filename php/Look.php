<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/** How many newer versions were there when somebody, or the daily look, last asked. Only a number for the menu, so it is never worth a question. */
final class Look
{
    public static function found(Server $server, int $count): void
    {
        $count > 0 ? Cache::put(self::key($server), $count, 3 * 86400) : Cache::forget(self::key($server));
    }

    /** Geyser and Floodgate are counted by themselves: their makers have a list of their own. */
    public static function cross(Server $server, int $count): void
    {
        $count > 0 ? Cache::put("market:cross-news:{$server->id}", $count, 3 * 86400) : Cache::forget("market:cross-news:{$server->id}");
    }

    public static function known(Server $server): int
    {
        return (int) Cache::get(self::key($server), 0) + (int) Cache::get("market:cross-news:{$server->id}", 0);
    }

    private static function key(Server $server): string
    {
        return "market:news:{$server->id}";
    }
}
