<?php

declare(strict_types=1);

namespace Market;

use ZipArchive;

/** A zip from Thunderstore: which of its files go into the mod's own folder. */
final class Bundle
{
    /** @return array<string, array{at: int, size: int}> by path inside of the folder */
    public static function entries(string $file): array
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new Trouble('odd', ['name' => 'zip']);
        }
        try {
            $found = $names = [];
            $bytes = 0;
            for ($at = 0; $at < $zip->numFiles; $at++) {
                $about = $zip->statIndex($at, ZipArchive::FL_ENC_RAW);
                $name = str_replace('\\', '/', (string) $about['name']); // Windows tools write zips with their own slash
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if (! Names::isPath($name)) {
                    throw new Trouble('pack_path', ['name' => mb_substr((string) preg_replace('/\p{C}/u', '?', mb_scrub($name)), 0, 100)]);
                }
                $path = (string) preg_replace('#^(BepInEx/)?plugins/#i', '', $name);
                if (preg_match('#^(BepInEx/)?(patchers|monomod|core|config)/#i', $path)) {
                    // These belong into folders next to the plugins, together with files of others.
                    throw new Trouble('byhand');
                }
                $bytes += $about['size'];
                if ($bytes > Shelf::limit() * 5 || count($found) > 2000) {
                    throw new Trouble('large', ['name' => basename($path)]);
                }
                // "A.dll" and "a.dll" would be one file on some machines and two on others.
                if (isset($names[$low = mb_strtolower($path)])) {
                    throw new Trouble('twice', ['name' => basename($path)]);
                }
                $names[$low] = true;
                $found[$path] = ['at' => $at, 'size' => (int) $about['size']];
            }

            return $found === [] ? throw new Trouble('odd', ['name' => 'zip']) : $found;
        } finally {
            $zip->close();
        }
    }
}
