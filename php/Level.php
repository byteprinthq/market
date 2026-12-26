<?php

declare(strict_types=1);

namespace Market;

/**
 * level.dat of a Bedrock world: eight bytes in front (a number and the length), then NBT with the low byte first.
 * Only what is needed: which version wrote it last, and the switches for experiments.
 */
final class Level
{
    private const int DEEP = 64;

    /** "1.26.71.1", or null when the file says nothing. */
    public static function version(string $data): ?string
    {
        $at = self::root($data)['lastOpenedWithVersion'] ?? null;
        if ($at === null || $at['type'] !== 9 || ord($data[$at['from']]) !== 3) {
            return null;
        }
        $count = min(5, self::int($data, $at['from'] + 1));
        $parts = [];
        for ($one = 0; $one < $count; $one++) {
            $parts[] = self::int($data, $at['from'] + 5 + $one * 4);
        }

        return count($parts) < 3 || $parts === array_fill(0, count($parts), 0) ? null : implode('.', array_slice($parts, 0, 4));
    }

    /** @return array<string, int> */
    public static function experiments(string $data): array
    {
        $at = self::root($data)['experiments'] ?? null;
        $found = [];
        foreach ($at !== null && $at['type'] === 10 ? self::inside($data, $at['from'], 1) : [] as $name => $tag) {
            if ($tag['type'] === 1) {
                $found[$name] = ord($data[$tag['from']]);
            }
        }

        return $found;
    }

    /** @param array<string, int|null> $set null takes the switch away */
    public static function with(string $data, array $set): string
    {
        $root = self::root($data);
        if ($root === []) {
            throw new Trouble('level');
        }
        $at = $root['experiments'] ?? null;
        if ($at !== null && $at['type'] !== 10) {
            throw new Trouble('level');
        }
        $new = '';
        $all = array_filter($set + self::experiments($data), fn (?int $value): bool => $value !== null);
        foreach ($all as $name => $value) {
            $new .= "\x01".pack('v', strlen((string) $name)).$name.chr($value);
        }
        // Whatever else lies in there and is no switch stays.
        foreach ($at === null ? [] : self::inside($data, $at['from'], 1) as $tag) {
            $new .= $tag['type'] === 1 ? '' : substr($data, $tag['at'], $tag['to'] - $tag['at']);
        }
        $new = "\x0a".pack('v', 11).'experiments'.$new."\x00";
        $end = max(array_column($root, 'to'));
        $data = $at === null ? substr($data, 0, $end).$new.substr($data, $end) : substr($data, 0, $at['at']).$new.substr($data, $at['to']);

        return substr($data, 0, 4).pack('V', strlen($data) - 8).substr($data, 8);
    }

    /** @return array<string, array{type: int, at: int, from: int, to: int}> the tags at the top; empty when this is no level.dat */
    private static function root(string $data): array
    {
        try {
            if (strlen($data) < 16 || self::int($data, 4) > strlen($data) - 8 || $data[8] !== "\x0a") {
                return [];
            }

            return self::inside($data, 11 + self::short($data, 9), 0);
        } catch (Trouble) {
            return [];
        }
    }

    /** @return array<string, array{type: int, at: int, from: int, to: int}> at: the tag itself, from: its content, to: behind it */
    private static function inside(string $data, int $at, int $depth): array
    {
        $found = [];
        while (count($found) < 5000) {
            $type = self::byte($data, $at);
            if ($type === 0) {
                return $found;
            }
            $long = self::short($data, $at + 1);
            $name = substr($data, $at + 3, $long);
            $from = $at + 3 + $long;
            $to = self::skip($data, $type, $from, $depth + 1);
            $found[$name] = ['type' => $type, 'at' => $at, 'from' => $from, 'to' => $to];
            $at = $to;
        }
        throw new Trouble('level');
    }

    private static function skip(string $data, int $type, int $at, int $depth): int
    {
        if ($depth > self::DEEP) {
            throw new Trouble('level');
        }
        $to = match ($type) {
            1 => $at + 1, 2 => $at + 2, 3, 5 => $at + 4, 4, 6 => $at + 8,
            7 => $at + 4 + self::int($data, $at),
            8 => $at + 2 + self::short($data, $at),
            11 => $at + 4 + 4 * self::int($data, $at),
            12 => $at + 4 + 8 * self::int($data, $at),
            9 => self::list($data, $at, $depth),
            10 => self::past($data, $at, $depth),
            default => throw new Trouble('level'),
        };

        return $to > strlen($data) ? throw new Trouble('level') : $to;
    }

    /** Where a part with others in it ends. Nothing is kept on the way: a strange file may hold hundreds of thousands of them inside one another. */
    private static function past(string $data, int $at, int $depth): int
    {
        while (($type = self::byte($data, $at)) !== 0) {
            $at = self::skip($data, $type, $at + 3 + self::short($data, $at + 1), $depth + 1);
        }

        return $at + 1;
    }

    private static function list(string $data, int $at, int $depth): int
    {
        [$type, $count, $at] = [self::byte($data, $at), self::int($data, $at + 1), $at + 5];
        // An empty kind takes no room: a list of a billion of them would never end.
        if ($count > strlen($data) || ($type === 0 && $count > 0)) {
            throw new Trouble('level');
        }
        for ($one = 0; $one < $count; $one++) {
            $at = self::skip($data, $type, $at, $depth + 1);
        }

        return $at;
    }

    private static function byte(string $data, int $at): int
    {
        return isset($data[$at]) ? ord($data[$at]) : throw new Trouble('level');
    }

    private static function short(string $data, int $at): int
    {
        return self::byte($data, $at) | self::byte($data, $at + 1) << 8;
    }

    /** Lengths are never negative: such a file is refused. */
    private static function int(string $data, int $at): int
    {
        $value = self::short($data, $at) | self::short($data, $at + 2) << 16;

        return $value > 0x7FFFFFFF ? throw new Trouble('level') : $value;
    }
}
