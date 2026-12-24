<?php

declare(strict_types=1);

namespace Market;

/** server.properties: changes single lines and leaves every other line, its order and its remarks as they are. */
final class Properties
{
    /** @return array<string, string> */
    public static function read(string $text): array
    {
        $all = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*([^#!=:\s][^=:\s]*)\s*[=:]\s*(.*)$/', $line, $part)) {
                $all[$part[1]] = stripslashes($part[2]);
            }
        }

        return $all;
    }

    /** @param array<string, string|null> $set null takes the line away */
    public static function change(string $text, array $set): string
    {
        $end = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $lines = $text === '' ? [] : (preg_split('/\R/', rtrim($text, "\r\n")) ?: []);
        foreach ($set as $key => $value) {
            $new = $value === null ? null : $key.'='.strtr($value, ['\\' => '\\\\', "\n" => '', "\r" => '']);
            $done = false;
            foreach ($lines as $at => $line) {
                if (preg_match('/^\s*'.preg_quote($key, '/').'\s*[=:]/', (string) $line)) {
                    $lines[$at] = $done ? null : $new;
                    $done = true;
                }
            }
            $lines = array_values(array_filter($lines, fn (?string $line): bool => $line !== null));
            if (! $done && $new !== null) {
                $lines[] = $new;
            }
        }

        return implode($end, $lines).$end;
    }
}
