<?php

declare(strict_types=1);

namespace Market;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Settings in YAML: changes single entries, wherever they are nested, and leaves every other line and remark as it is. */
final class Nested
{
    /** The whole file as values. Null: it cannot be read. @return array<string, mixed>|null */
    public static function read(string $text): ?array
    {
        try {
            $all = Yaml::parse($text);
        } catch (ParseException) {
            return null;
        }

        return $all === null ? [] : (is_array($all) ? $all : null);
    }

    public static function value(string $text, string $path): mixed
    {
        return data_get(self::read($text) ?? [], $path);
    }

    /** The lines of one entry as they stand there, with everything below it. */
    public static function raw(string $text, string $path): ?string
    {
        $lines = self::lines($text);
        $at = self::find($lines, explode('.', $path));

        return $at === null ? null : implode("\n", array_slice($lines, $at[0], $at[1] - $at[0]));
    }

    /**
     * @param  array<string, scalar|list<string>|null>  $set  by path, "bedrock.port"; null takes the entry away
     */
    public static function change(string $text, array $set): string
    {
        $end = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $lines = self::lines($text);
        foreach ($set as $path => $value) {
            $lines = self::put($lines, explode('.', $path), $value === null ? null : fn (string $name, int $indent): array => self::write($name, $value, $indent));
        }
        $now = implode($end, $lines).($lines === [] ? '' : $end);
        $said = self::read($now);
        // Written in a way we do not know, as {port: 1} on one line: then nothing is changed rather than something broken.
        foreach ($set as $path => $value) {
            if ($said === null || data_get($said, $path) !== $value) {
                throw new Trouble('config');
            }
        }

        return $now;
    }

    /** Puts lines back that raw() has given; null: the entry was not there. */
    public static function back(string $text, string $path, ?string $raw): string
    {
        $end = str_contains($text, "\r\n") ? "\r\n" : "\n";
        // The file may have been written anew since then, with other spaces in front: the lines go in as deep as their neighbours stand now.
        $lines = self::put(self::lines($text), explode('.', $path), $raw === null ? null : function (string $name, int $indent) use ($raw): array {
            $lines = explode("\n", $raw);
            $more = $indent - self::indent($lines[0]);

            return array_map(fn (string $line): string => $more >= 0 ? (trim($line) === '' ? $line : str_repeat(' ', $more).$line) : substr($line, min(-$more, self::indent($line))), $lines);
        });

        return implode($end, $lines).($lines === [] ? '' : $end);
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        return trim($text) === '' ? [] : (preg_split('/\R/', rtrim($text)) ?: []);
    }

    private static function indent(string $line): int
    {
        return strlen($line) - strlen(ltrim($line, ' '));
    }

    private static function says(string $line): bool
    {
        return trim($line) !== '' && ! str_starts_with(ltrim($line), '#');
    }

    /**
     * From where to where an entry goes, and where the entries of the last parent that exists end.
     *
     * @param  list<string>  $lines
     * @param  list<string>  $path
     * @return array{int, int, int}|null first line, line after the last one, indent
     */
    private static function find(array $lines, array $path, int $from = 0, ?int $to = null, int $above = -1): ?array
    {
        $to ??= count($lines);
        $indent = null;
        for ($at = $from; $at < $to; $at++) {
            if (! self::says($lines[$at])) {
                continue;
            }
            $indent ??= self::indent($lines[$at]);
            if ($indent <= $above) {
                return null;
            }
            if (self::indent($lines[$at]) !== $indent || ! preg_match('/^\s*(["\']?)'.preg_quote($path[0], '/').'\1\s*:(\s|$)/', $lines[$at])) {
                continue;
            }
            $last = $at + 1;
            for ($next = $at + 1; $next < $to; $next++) {
                if (! self::says($lines[$next])) {
                    continue;
                }
                // A list may stand at the same height as its name.
                if (self::indent($lines[$next]) < $indent || (self::indent($lines[$next]) === $indent && ! str_starts_with(ltrim($lines[$next]), '- '))) {
                    break;
                }
                $last = $next + 1;
            }

            return count($path) === 1 ? [$at, $last, $indent] : self::find($lines, array_slice($path, 1), $at + 1, $last, $indent);
        }

        return null;
    }

    /**
     * @param  list<string>  $lines
     * @param  list<string>  $path
     * @param  callable(string, int): list<string>|null  $new
     * @return list<string>
     */
    private static function put(array $lines, array $path, ?callable $new): array
    {
        $name = $path[count($path) - 1];
        $at = self::find($lines, $path);
        if ($at !== null) {
            array_splice($lines, $at[0], $at[1] - $at[0], $new === null ? [] : $new($name, $at[2]));

            return $lines;
        }
        if ($new === null) {
            return $lines;
        }
        if (count($path) === 1) {
            return [...$lines, ...$new($name, 0)];
        }
        $parent = array_slice($path, 0, -1);
        if (self::find($lines, $parent) === null) {
            $lines = self::put($lines, $parent, fn (string $name, int $indent): array => [str_repeat(' ', $indent)."$name:"]);
        }
        [$from, $to, $indent] = self::find($lines, $parent) ?? throw new Trouble('config');
        $inside = array_find(array_slice($lines, $from + 1, $to - $from - 1), fn (string $line): bool => self::says($line));
        array_splice($lines, $to, 0, $new($name, $inside === null ? $indent + 2 : self::indent($inside)));

        return $lines;
    }

    /** @param scalar|list<string> $value @return list<string> */
    private static function write(string $name, mixed $value, int $indent): array
    {
        $space = str_repeat(' ', $indent);
        if (is_array($value)) {
            return $value === [] ? ["$space$name: []"] : ["$space$name:", ...array_map(fn (string $one): string => "$space  - ".Yaml::dump($one), $value)];
        }

        return ["$space$name: ".Yaml::dump($value)];
    }
}
