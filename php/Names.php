<?php

declare(strict_types=1);

namespace Market;

/** Names of files that come from somebody else. What is not plainly a name in its folder is refused, never repaired. */
final class Names
{
    /** One file name, for something that is put into a folder we chose. */
    public static function file(string $name): string
    {
        if (str_contains($name, '/') || ! self::isPath($name)) {
            throw new Trouble('name', ['name' => mb_substr((string) mb_scrub($name), 0, 80)]);
        }

        return $name;
    }

    /** A path inside of a pack, always with forward slashes and below the server's folder. */
    public static function isPath(string $path): bool
    {
        if ($path === '' || strlen($path) > 1000 || ! mb_check_encoding($path, 'UTF-8')) {
            return false;
        }
        // Control signs, signs that turn the writing direction around, and what Windows reads as a path.
        if (preg_match('/[\p{Cc}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2069}\x{FEFF}\\\\:*?"<>|]/u', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || strlen($part) > 240 || trim($part) !== $part || str_ends_with($part, '.')) {
                return false;
            }
        }

        return strtolower(explode('/', $path)[0]) !== Node::HOME;
    }

    /** "Chunky-1.4.40.jar" and "chunky-bukkit-1.3.jar" are both "chunky": enough to notice a second copy. */
    public static function stem(string $name): string
    {
        $name = strtolower((string) preg_replace('/(\.jar|\.zip|\.cs)?(\.disabled)?$/i', '', $name));

        return trim((string) preg_replace('/[-_+ .]?(v?\d[\w.+-]*|bukkit|spigot|paper|fabric|forge|neoforge|quilt|velocity|mc.*)([-_+ .]|$).*/', '', $name), '-_+ .') ?: $name;
    }
}
