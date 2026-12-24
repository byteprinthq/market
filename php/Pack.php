<?php

declare(strict_types=1);

namespace Market;

use Market\Sources\Modrinth;
use Market\Sources\Sources;
use ZipArchive;

/** A modpack in Modrinth's format (.mrpack). It comes from a stranger, so every name and address in it is checked before anything is planned. */
final class Pack
{
    /** The places the format allows files to come from. */
    public const array HOSTS = ['cdn.modrinth.com', 'github.com', 'raw.githubusercontent.com', 'gitlab.com'];

    private const array LOADERS = ['fabric-loader' => 'fabric', 'quilt-loader' => 'quilt', 'forge' => 'forge', 'neoforge' => 'neoforge'];

    /** What belongs to the owner of the server and not to a pack. The first one is a consent only a person can give. */
    private const array NEVER = ['eula.txt'];

    private const array OWN = ['server.properties', 'ops.json', 'whitelist.json', 'banned-players.json', 'banned-ips.json', 'usercache.json', 'server-icon.png'];

    private const int MOST_FILES = 5000;

    private const int MOST_EXTRAS = 10000;

    private const int MOST_BYTES = 4 * 1024 * 1024 * 1024;

    /** @param list<array{path: string, url: string, size: int, sums: array<string, string>}> $files @param array<string, array{at: int, size: int}> $extras by path */
    private function __construct(
        public readonly string $name,
        public readonly string $number,
        public readonly ?string $game,
        public readonly ?string $loader,
        public readonly string $loaderVersion,
        public readonly array $files,
        public readonly array $extras,
        public readonly int $skipped,
    ) {}

    public static function open(string $file): self
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new Trouble('pack');
        }
        try {
            $at = $zip->locateName('modrinth.index.json');
            if ($at === false || $zip->statIndex($at)['size'] > 16 * 1024 * 1024) {
                throw new Trouble('pack');
            }
            $index = json_decode((string) $zip->getFromIndex($at), true);
            if (! is_array($index) || ($index['formatVersion'] ?? null) !== 1 || ($index['game'] ?? null) !== 'minecraft' || ! is_array($index['files'] ?? null) || count($index['files']) > self::MOST_FILES) {
                throw new Trouble('pack');
            }
            [$files, $skipped] = self::files($index['files']);
            $needs = is_array($index['dependencies'] ?? null) ? $index['dependencies'] : [];
            $loader = array_find_key($needs, fn (mixed $version, string|int $name): bool => isset(self::LOADERS[$name]));
            $word = fn (mixed $text): string => mb_substr((string) preg_replace('/[^\w.+ -]/u', '', is_string($text) ? mb_scrub($text) : ''), 0, 80);

            return new self($word($index['name'] ?? ''), $word($index['versionId'] ?? ''), $word($needs['minecraft'] ?? '') ?: null, $loader === null ? null : self::LOADERS[$loader], $loader === null ? '' : $word($needs[$loader]), $files, self::extras($zip), $skipped);
        } finally {
            $zip->close();
        }
    }

    /** @return array{list<array<string, mixed>>, int} */
    private static function files(array $listed): array
    {
        $files = [];
        $skipped = 0;
        foreach ($listed as $one) {
            $path = is_array($one) ? ($one['path'] ?? null) : null;
            if (! is_string($path) || ! Names::isPath($path)) {
                throw new Trouble('pack_path', ['name' => is_string($path) ? mb_substr((string) preg_replace('/\p{C}/u', '?', mb_scrub($path)), 0, 100) : '?']);
            }
            if (($one['env']['server'] ?? 'required') === 'unsupported') {
                $skipped++;
                continue;
            }
            $url = array_find(is_array($one['downloads'] ?? null) ? $one['downloads'] : [], fn (mixed $url): bool => is_string($url) && self::isAllowed($url));
            $sums = array_filter(array_intersect_key(is_array($one['hashes'] ?? null) ? $one['hashes'] : [], ['sha1' => 1, 'sha512' => 1]), fn (mixed $sum): bool => is_string($sum) && preg_match('/^([0-9a-f]{40}|[0-9a-f]{128})$/', $sum) === 1);
            if ($url === null || $sums === []) {
                throw new Trouble('pack_source', ['name' => basename($path)]);
            }
            if (($size = (int) ($one['fileSize'] ?? 0)) > Shelf::limit()) {
                throw new Trouble('large', ['name' => basename($path)]);
            }
            // Two names that differ in case only would be one file on some machines and two on others.
            $files[mb_strtolower($path)] = ['path' => $path, 'url' => $url, 'size' => max(0, $size), 'sums' => $sums];
        }

        return [array_values($files), $skipped];
    }

    public static function isAllowed(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && in_array(strtolower($parts['host'] ?? ''), self::HOSTS, true) && ! isset($parts['user']) && ($parts['port'] ?? 443) === 443;
    }

    /** What is in the folders overrides and server-overrides; the second one wins. @return array<string, array{at: int, size: int}> */
    private static function extras(ZipArchive $zip): array
    {
        $found = $names = [];
        $bytes = 0;
        foreach (['overrides/', 'server-overrides/'] as $folder) {
            for ($at = 0; $at < $zip->numFiles; $at++) {
                $about = $zip->statIndex($at, ZipArchive::FL_ENC_RAW);
                $name = (string) ($about['name'] ?? '');
                if (! str_starts_with($name, $folder) || str_ends_with($name, '/')) {
                    // "overrides\..\x" and "/overrides" are caught here: nothing outside of the two folders is ever read.
                    continue;
                }
                $path = substr($name, strlen($folder));
                if (! Names::isPath($path)) {
                    throw new Trouble('pack_path', ['name' => mb_substr((string) preg_replace('/\p{C}/u', '?', mb_scrub($path)), 0, 100)]);
                }
                $system = $rights = 0;
                if ($zip->getExternalAttributesIndex($at, $system, $rights) && $system === ZipArchive::OPSYS_UNIX && (($rights >> 16) & 0170000) === 0120000) {
                    throw new Trouble('pack_path', ['name' => $path]);
                }
                $bytes += $about['size'];
                if ($about['size'] > Shelf::limit() || $bytes > self::MOST_BYTES || count($found) >= self::MOST_EXTRAS) {
                    throw new Trouble('large', ['name' => basename($path)]);
                }
                // The same name in other letters is the same file: the last one wins, as between the two folders.
                $low = mb_strtolower($path);
                unset($found[$names[$low] ?? '']);
                $names[$low] = $path;
                $found[$path] = ['at' => $at, 'size' => (int) $about['size']];
            }
        }

        return $found;
    }

    /** Copies one file out of the pack, never more than the pack itself said it would be. */
    public static function copy(string $file, int $at, int $size, string $to): void
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new Trouble('pack');
        }
        $in = $zip->getStreamIndex($at);
        $out = fopen($to, 'wb');
        if ($in === false || $out === false) {
            throw new Trouble('pack');
        }
        $copied = stream_copy_to_stream($in, $out, $size + 1);
        fclose($in);
        fclose($out);
        $zip->close();
        if ($copied !== $size) {
            throw new Trouble('pack');
        }
    }

    /** What the pack would do to this server. Also stops here when one of its parts is not wanted by the owner. @return array<string, mixed> */
    public function review(Change $change, Setup $setup, Node $node): array
    {
        $sums = array_values(array_filter(array_map(fn (array $file): ?string => $file['sums']['sha1'] ?? null, $this->files)));
        foreach ($sums === [] || ! Sources::on('modrinth') ? [] : $this->projects($sums) as $project) {
            if (Sources::blocked($project)) {
                throw new Trouble('blocked', ['name' => $project['title']]);
            }
        }
        [$replaced, $left] = $this->meets($node);

        return [
            'game' => $this->game, 'loader' => $this->loader, 'loader_version' => $this->loaderVersion, 'number' => $this->number,
            'fits' => ($this->loader === null || $this->loader === $setup->software || ($this->loader === 'fabric' && $setup->software === 'quilt')) && ($this->game === null || $this->game === $setup->game),
            'largest' => max([0, ...array_column($this->files, 'size'), ...array_column($this->extras, 'size')]),
            'files' => count($this->files), 'extras' => count($this->extras), 'size' => array_sum(array_column($this->files, 'size')) + array_sum(array_column($this->extras, 'size')), 'skipped' => $this->skipped,
            'replaced' => count($replaced), 'replaces' => array_slice($replaced, 0, 100), 'left' => $left,
            'others' => count($this->others($change, $setup, $node)), 'before' => self::last($change)?->about['title'], 'outdated' => count($this->outdated($change, $node)),
        ];
    }

    /** @param list<string> $sums @return array<string, array<string, mixed>> */
    private function projects(array $sums): array
    {
        $modrinth = new Modrinth;
        $known = $modrinth->known($sums);

        return $known === [] ? [] : $modrinth->projects(array_column($known, 'project'));
    }

    /** @return array{list<string>, list<string>} what is there and gets replaced, what is left as it is */
    private function meets(Node $node): array
    {
        $replaced = $left = [];
        foreach ([...array_column($this->files, 'path'), ...$this->extraPaths()] as $path) {
            if ($this->isOwn($path, $node)) {
                $left[] = $path;
            } elseif ($node->stat($path) !== null) {
                $replaced[] = $path;
            }
        }

        return [array_values(array_unique($replaced)), $left];
    }

    private function isOwn(string $path, Node $node): bool
    {
        $name = mb_strtolower($path);

        return in_array($name, self::NEVER, true) || (in_array($name, self::OWN, true) || (! str_contains($name, '/') && str_ends_with($name, '.jar'))) && $node->stat($path) !== null;
    }

    /** Mods that are there and belong neither to this pack nor to the one before. @return list<string> */
    private function others(Change $change, Setup $setup, Node $node): array
    {
        $mine = $this->mine();
        $before = array_fill_keys(self::fromLast($change), true);

        return array_values(array_filter(array_column(array_filter((new Shelf($change->server, $setup, $node))->all(), fn (array $one): bool => $one['type'] === 'mod'), 'path'), fn (string $path): bool => ! isset($mine[$path]) && ! isset($before[$path])));
    }

    /** Downloads of the pack before that the new one no longer has. Its settings stay. @return list<string> */
    private function outdated(Change $change, Node $node): array
    {
        $mine = $this->mine();

        return array_values(array_filter(self::fromLast($change), fn (string $path): bool => ! isset($mine[$path]) && $node->stat($path) !== null));
    }

    /** @return array<string, true> every path of this pack, letter by letter: an old "Mod.jar" beside a new "mod.jar" has to go */
    private function mine(): array
    {
        return array_fill_keys([...array_column($this->files, 'path'), ...$this->extraPaths()], true);
    }

    /** @return list<string> */
    private function extraPaths(): array
    {
        return array_map(strval(...), array_keys($this->extras));
    }

    private static function last(Change $change): ?Change
    {
        return Change::query()->where('server_id', $change->server_id)->where('kind', 'pack')->where('status', 'done')->whereKeyNot($change->id)->latest('id')->first();
    }

    /** @return list<string> */
    private static function fromLast(Change $change): array
    {
        return self::last($change)?->steps()->where('act', 'put')->pluck('path')->all() ?? [];
    }

    /** @return list<array{act: string, path: string, data: array<string, mixed>}> */
    public function steps(Change $change, Setup $setup, Node $node, bool $aside, ?string $backup): array
    {
        $steps = $backup === null ? [] : [['act' => 'backup', 'path' => '', 'data' => ['backup' => $backup]]];
        foreach ([...$this->outdated($change, $node), ...($aside ? $this->others($change, $setup, $node) : [])] as $path) {
            $steps[] = ['act' => 'aside', 'path' => $path, 'data' => []];
        }
        $extras = array_fill_keys(array_map(mb_strtolower(...), $this->extraPaths()), true);
        foreach ($this->files as $file) {
            if (! isset($extras[mb_strtolower($file['path'])]) && ! $this->isOwn($file['path'], $node)) {
                $steps[] = ['act' => 'put', 'path' => $file['path'], 'data' => ['title' => basename($file['path']), 'url' => $file['url'], 'size' => $file['size'], 'sums' => $file['sums'], 'pack' => true, 'old' => $node->stat($file['path']) !== null ? [$file['path']] : [], 'origin' => null]];
            }
        }
        foreach ($this->extras as $path => $extra) {
            $path = (string) $path;
            if (! $this->isOwn($path, $node)) {
                $steps[] = ['act' => 'entry', 'path' => $path, 'data' => ['title' => basename($path)] + $extra + ['old' => $node->stat($path) !== null ? [$path] : [], 'origin' => null]];
            }
        }

        return $steps;
    }
}
