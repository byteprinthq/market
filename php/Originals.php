<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/** Pictures as they came from the sources, in a folder nobody can open from outside. */
final class Originals
{
    public const int MOST_BYTES = 6 * 1024 * 1024;

    public static function folder(): string
    {
        File::ensureDirectoryExists($folder = storage_path('app/private/market/pictures'), 0770);

        return $folder;
    }

    public static function path(string $address): string
    {
        return self::folder().'/'.hash('sha256', $address);
    }

    /** Where the picture lies, fetched if it is not there yet. */
    public static function one(string $address): string
    {
        $path = self::path($address);
        if (! is_file($path)) {
            File::put($path, Outside::get($address, ['Accept' => 'image/*'], 10, self::MOST_BYTES)->body(), true);
        }

        return $path;
    }

    /**
     * Many at the same time. One that is sent on to another address, or too large for this, is null: it is asked for by itself.
     *
     * @param  list<string>  $addresses
     * @return array<string, string|null> path by address; one that cannot be had is not in it
     */
    public static function fetch(array $addresses): array
    {
        $found = $open = [];
        foreach ($addresses as $address) {
            if (is_file($path = self::path($address))) {
                $found[$address] = $path;
            } elseif (! Cache::has('market:gone:'.basename($path))) {
                $open[] = $address;
            }
        }
        $there = count($found);
        foreach (Outside::many($open, ['Accept' => 'image/*'], 8, 2 * 1024 * 1024) as $address => $body) {
            if ($body !== null) {
                File::put(self::path($address), $body, true);
            }
            $found[$address] = $body === null ? null : self::path($address);
        }
        // Asking again at once would only be rude.
        foreach (count($found) - $there === count($open) ? [] : $open as $address) {
            if (! array_key_exists($address, $found)) {
                Cache::put('market:gone:'.basename(self::path($address)), true, 600);
            }
        }

        return $found;
    }
}
