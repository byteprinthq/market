<?php

declare(strict_types=1);

namespace Market;

use RuntimeException;

/**
 * The folders Market keeps in the panel. On an ordinary panel the scheduler runs as root and the pages and the queue as the web server. Whoever comes first
 * makes a folder, so what root makes is handed to the owner of the panel's storage. Else nobody could send or read a pack from then on.
 */
final class Place
{
    private const array FOLDERS = ['app/private', 'app/private/market', 'app/private/market/packs', 'app/private/market/merged', 'app/private/market/pictures'];

    public static function folder(string $name): string
    {
        $folder = storage_path("app/private/market/$name");
        if (! is_dir($folder) && ! @mkdir($folder, 0770, true) && ! is_dir($folder)) {
            throw new RuntimeException("The panel cannot write to $folder. Its owner has to be the user of the web server.");
        }
        self::mend();

        return $folder;
    }

    /** Only root can do it, and only root has to: also for folders an earlier version left behind. */
    public static function mend(): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0 || ! is_dir(storage_path('app/private/market'))) {
            return;
        }
        $owner = (int) @fileowner(storage_path('app'));
        $group = (int) @filegroup(storage_path('app'));
        foreach ($owner === 0 ? [] : self::FOLDERS as $name) {
            $folder = storage_path($name);
            if (is_link($folder) || ! is_dir($folder) || fileowner($folder) !== 0) {
                continue;
            }
            $inside = $name === 'app/private' ? [] : array_filter(glob("$folder/*") ?: [], is_file(...));
            foreach ([$folder, ...$inside] as $one) {
                @lchown($one, $owner);
                @lchgrp($one, $group);
            }
        }
        clearstatcache();
    }
}
