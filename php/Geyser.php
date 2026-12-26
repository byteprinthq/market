<?php

declare(strict_types=1);

namespace Market;

use Market\Sources\Modrinth;
use Market\Sources\Sources;

/**
 * The newest Geyser and Floodgate, from the makers' own list of builds, and which servers they are made for.
 * Pages: geysermc.org/wiki/geyser/supported-versions, geysermc.org/wiki/geyser/setup, geysermc.org/wiki/floodgate/setup.
 */
final class Geyser
{
    private const string AT = 'https://download.geysermc.org/v2/projects';

    /** Which file a software takes, where it goes and where its settings lie. */
    public const array PLATFORMS = [
        'spigot' => ['software' => ['paper', 'purpur', 'folia', 'spigot', 'bukkit'], 'folder' => 'plugins', 'jar' => 'Geyser-Spigot.jar', 'home' => 'plugins/Geyser-Spigot', 'floodgate' => ['spigot', 'floodgate-spigot.jar', 'plugins/floodgate'], 'loader' => 'paper'],
        'velocity' => ['software' => ['velocity'], 'folder' => 'plugins', 'jar' => 'Geyser-Velocity.jar', 'home' => 'plugins/Geyser-Velocity', 'floodgate' => ['velocity', 'floodgate-velocity.jar', 'plugins/floodgate'], 'loader' => 'velocity'],
        'bungeecord' => ['software' => ['waterfall', 'bungeecord'], 'folder' => 'plugins', 'jar' => 'Geyser-BungeeCord.jar', 'home' => 'plugins/Geyser-BungeeCord', 'floodgate' => ['bungee', 'floodgate-bungee.jar', 'plugins/floodgate'], 'loader' => 'bungeecord'],
        'fabric' => ['software' => ['fabric'], 'folder' => 'mods', 'jar' => 'Geyser-Fabric.jar', 'home' => 'config/Geyser-Fabric', 'floodgate' => [null, 'Floodgate-Fabric.jar', 'config/floodgate'], 'loader' => 'fabric'],
        'neoforge' => ['software' => ['neoforge'], 'folder' => 'mods', 'jar' => 'Geyser-NeoForge.jar', 'home' => 'config/Geyser-NeoForge', 'floodgate' => [null, 'Floodgate-NeoForge.jar', 'config/floodgate'], 'loader' => 'neoforge'],
    ];

    /** The oldest game version Geyser-Spigot runs on. */
    public const string OLDEST = '1.20.5';

    public const int JAVA = 21;

    /** Names of files that are one of the two, also put there by hand. floodgate-linker.jar is somebody else's: without a software only a number may follow. */
    public const string NAMED = '/^((geyser|floodgate)[-_ ]?(spigot|velocity|bungee(cord)?|fabric|neoforge)(?![a-z])|floodgate(?=[-_ ]*(v?\d|\(|\.jar$))).*\.jar$/i';

    public static function platform(?string $software): ?string
    {
        return array_find_key(self::PLATFORMS, fn (array $one): bool => in_array($software, $one['software'], true));
    }

    /** @return array{version: string, build: int, url: string, sums: array<string, string>, date: string} */
    public static function newest(string $project, string $download): array
    {
        $said = Ask::json('geysermc', self::AT."/$project/versions/latest/builds/latest", minutes: 30, keep: 1440);
        $file = $said['downloads'][$download] ?? null;
        [$version, $build, $sum] = [$said['version'] ?? '', $said['build'] ?? 0, $file['sha256'] ?? ''];
        // The address is put together from these: a word that is not one is no answer.
        if (! is_string($version) || ! preg_match('/^\d+(\.\d+){1,3}$/D', $version) || ! is_int($build) || $build < 1 || ! is_string($sum) || ! preg_match('/^[0-9a-f]{64}$/D', $sum)) {
            throw new Trouble('refused', ['name' => 'geysermc.org', 'status' => 200]);
        }

        return ['version' => $version, 'build' => $build, 'url' => self::AT."/$project/versions/$version/builds/$build/downloads/$download", 'sums' => ['sha256' => $sum], 'date' => (string) ($said['time'] ?? '')];
    }

    /** The game versions the newest Geyser names for this loader, newest first. Empty when nobody can say it. @return list<string> */
    public static function games(string $loader): array
    {
        if (! Sources::on('modrinth')) {
            return [];
        }
        foreach (array_slice(Modrinth::games(), 0, 5) as $game) {
            $found = self::listed('geyser', $loader, $game);
            if ($found !== []) {
                $games = array_values(array_filter($found[0]['games'], fn (string $one): bool => preg_match('/^\d+(\.\d+){1,2}$/D', $one) === 1));
                usort($games, fn (string $a, string $b): int => version_compare($b, $a));

                return $games;
            }
        }

        return [];
    }

    /** Something of Modrinth for this loader and game: the newest release, or the newest of all where only that one knows the game. @return array<string, mixed>|null */
    public static function beside(string $project, string $loader, string $game): ?array
    {
        $found = array_values(array_filter(self::listed($project, $loader, $game), fn (array $one): bool => ($one['file']['sums'] ?? []) !== [] && $one['away'] === null));

        return array_find($found, fn (array $one): bool => $one['channel'] === 'release') ?? $found[0] ?? null;
    }

    /** @return list<array<string, mixed>> newest first */
    private static function listed(string $project, string $loader, string $game): array
    {
        if (! Sources::on('modrinth')) {
            return [];
        }
        $found = (new Modrinth)->only($project, $loader, $game);
        usort($found, fn (array $a, array $b): int => strcmp($b['date'], $a['date']));

        return $found;
    }
}
