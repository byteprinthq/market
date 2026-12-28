<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Date;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;

/**
 * Has anybody touched a server since a change was started on it? Only when nobody has may the change take itself back: what a person did in the
 * meantime is theirs. In doubt the answer is yes.
 *
 * The extension Versions has the same rule in its Since.php. Neither needs the other: change both.
 */
final class Since
{
    /** Where add-ons lie, and the main folder with the server file. */
    private const array FOLDERS = ['', 'plugins', 'mods'];

    /** The node tells the panel once a minute what people did in the console and over SFTP. So long nobody can know. */
    public const int TELLS = 75;

    /** Looking at something, and what belongs to backups, changes nothing. */
    private const string HARMLESS = '/^(server:(file\.(read|download)|sftp\.denied|backup\..+|versions\..+|subuser\..+)|market:.+)$/';

    /**
     * Written down right before the start.
     *
     * @param  callable(string): array<string, array{size: int, changed: string}>  $list  what lies in a folder, by name
     * @return array{at: int, files: string, set: string}
     */
    public static function mark(Server $server, callable $list): array
    {
        return ['at' => Date::now()->getTimestamp(), 'files' => self::files($list), 'set' => self::set($server)];
    }

    /** Our own start stands in the log as well: everything up to it is not somebody else's. */
    public static function begun(): int
    {
        return (int) ActivityLog::query()->max('id');
    }

    /**
     * @param  callable(string): array<string, array{size: int, changed: string}>  $list
     * @param  array{at: int, files: string, set: string}  $mark
     * @return 'person'|'settings'|'files'|null null: nobody has touched anything
     */
    public static function touched(Server $server, callable $list, array $mark, int $begun): ?string
    {
        $did = ActivityLog::query()->where('id', '>', $begun)
            ->whereHas('subjects', fn ($query) => $query->where('subject_type', $server->getMorphClass())->where('subject_id', $server->id))
            ->pluck('event')->contains(fn (string $event): bool => preg_match(self::HARMLESS, $event) !== 1);

        return match (true) {
            $did => 'person',
            self::set($server->fresh() ?? $server) !== $mark['set'] => 'settings',
            self::files($list) !== $mark['files'] => 'files',
            default => null,
        };
    }

    /** Only the jars: the software writes all kinds of other files when it starts. */
    private static function files(callable $list): string
    {
        $all = [];
        foreach (self::FOLDERS as $folder) {
            foreach ($list($folder) as $name => $one) {
                if (str_ends_with(strtolower((string) $name), '.jar')) {
                    $all["$folder/$name"] = [$one['size'], $one['changed']];
                }
            }
        }
        ksort($all);

        return hash('sha256', (string) json_encode($all));
    }

    private static function set(Server $server): string
    {
        return hash('sha256', (string) json_encode([$server->egg_id, $server->startup, $server->image, $server->memory,
            ServerVariable::query()->where('server_id', $server->id)->orderBy('variable_id')->pluck('variable_value', 'variable_id')->all()]));
    }

    /**
     * The lines of the console that say why, for the message. The last ones when none of them does.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function said(array $lines): array
    {
        $lines = array_values(array_filter(array_map(fn (mixed $line): string => mb_substr(trim((string) preg_replace('/\x1b\[[\d;?]*[A-Za-z]|\p{C}/u', '', mb_scrub((string) $line))), 0, 300), $lines), fn (string $line): bool => $line !== ''));
        $why = array_values(array_filter($lines, fn (string $line): bool => preg_match('/error|exception|caused by|requires|missing|incompatible|unsupported|could not|unable to|failed|crash/i', $line) === 1 && ! preg_match('/^at [\w.$]+\(/', $line)));

        return array_slice($why === [] ? $lines : $why, $why === [] ? -6 : 0, 6);
    }

    /** Was it up after all? Then it did start, and what came later is something else. @param list<string> $lines */
    public static function wasUp(array $lines): bool
    {
        return array_any($lines, fn (mixed $line): bool => preg_match('/\bDone \([\d.,]+ ?m?s\)!|logged in with entity id|Listening on \//', (string) $line) === 1);
    }
}
