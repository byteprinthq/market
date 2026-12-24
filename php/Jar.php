<?php

declare(strict_types=1);

namespace Market;

use Symfony\Component\Yaml\Yaml;
use Throwable;
use ZipArchive;

/** What a file says about itself: the small description every plugin, mod and data pack carries. */
final class Jar
{
    /** @return array{kind: string, name: string, version: string, text: string}|null null when this is no archive at all */
    public static function about(string $path): ?array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            foreach ([
                'paper-plugin.yml' => 'plugin', 'plugin.yml' => 'plugin', 'bungee.yml' => 'plugin', 'velocity-plugin.json' => 'plugin',
                'fabric.mod.json' => 'mod', 'quilt.mod.json' => 'mod', 'META-INF/neoforge.mods.toml' => 'mod', 'META-INF/mods.toml' => 'mod', 'mcmod.info' => 'mod', 'pack.mcmeta' => 'datapack', 'manifest.json' => 'mod',
            ] as $name => $kind) {
                $at = $zip->locateName($name);
                if ($at === false || ($zip->statIndex($at)['size'] ?? PHP_INT_MAX) > 262144) {
                    continue;
                }
                $said = self::read($name, (string) $zip->getFromIndex($at));
                if ($said['name'] !== '' || $kind === 'datapack') {
                    return ['kind' => $kind] + array_map(fn (string $text): string => mb_substr(trim((string) preg_replace('/\p{C}+/u', ' ', mb_scrub($text))), 0, 200), $said);
                }
            }

            return ['kind' => 'other', 'name' => '', 'version' => '', 'text' => ''];
        } finally {
            $zip->close();
        }
    }

    /** @return array{name: string, version: string, text: string} */
    public static function read(string $file, string $text): array
    {
        $word = fn (mixed $value): string => is_scalar($value) && ! str_contains((string) $value, '${') ? (string) $value : '';
        try {
            $all = match (pathinfo($file, PATHINFO_EXTENSION)) {
                'yml' => Yaml::parse($text),
                'toml' => self::toml($text),
                default => json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? '', true),
            };
        } catch (Throwable) {
            $all = null;
        }
        $all = is_array($all) ? $all : [];
        if ($file === 'mcmod.info') {
            $all = $all['modList'][0] ?? $all[0] ?? [];
        }
        if ($file === 'quilt.mod.json') {
            $all = ['version' => $all['quilt_loader']['version'] ?? ''] + ($all['quilt_loader']['metadata'] ?? []);
        }

        return [
            'name' => $word($all['name'] ?? $all['displayName'] ?? $all['id'] ?? ''),
            'version' => $word($all['version'] ?? $all['version_number'] ?? ''),
            'text' => $word($all['description'] ?? $all['pack']['description'] ?? ''),
        ];
    }

    /** Only the few plain lines we need of the first [[mods]] block. @return array<string, string> */
    private static function toml(string $text): array
    {
        $found = [];
        foreach (['displayName', 'version', 'description'] as $key) {
            if (preg_match('/^\s*'.$key.'\s*=\s*(?:"""(.*?)"""|\'\'\'(.*?)\'\'\'|"([^"\n]*)"|\'([^\'\n]*)\')/ms', $text, $part)) {
                $found[$key] = (string) end($part);
            }
        }

        return $found;
    }
}
