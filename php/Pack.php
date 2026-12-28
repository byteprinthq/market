<?php

declare(strict_types=1);

namespace Market;

use Market\Sources\CurseForge;
use Market\Sources\Modrinth;
use Market\Sources\Sources;
use ZipArchive;

/** A modpack in Modrinth's format (.mrpack) or in CurseForge's (a zip with a manifest.json). It comes from a stranger, so every name and address in it is checked before anything is planned. */
final class Pack
{
    /** The places the format allows files to come from. */
    public const array HOSTS = ['cdn.modrinth.com', 'github.com', 'raw.githubusercontent.com', 'gitlab.com'];

    /** Where CurseForge keeps its files; only for its own packs. */
    public const array CURSE = ['edge.forgecdn.net', 'mediafilez.forgecdn.net', 'mediafiles.forgecdn.net', 'media.forgecdn.net'];

    /** What makers put into a server pack that belongs to the software and not to the pack. */
    private const string SOFTWARE = '/^(libraries|versions|\.fabric|\.quilt|\.mixin\.out|logs|crash-reports|world)\/|^[^\/]+\.(jar|sh|bat|cmd|ps1|exe|command|log)$|^(user_jvm_args|variables)\.txt$/i';

    private const array LOADERS = ['fabric-loader' => 'fabric', 'quilt-loader' => 'quilt', 'forge' => 'forge', 'neoforge' => 'neoforge'];

    /** What belongs to the owner of the server and not to a pack. The first one is a consent only a person can give. */
    private const array NEVER = ['eula.txt'];

    private const array OWN = ['server.properties', 'ops.json', 'whitelist.json', 'banned-players.json', 'banned-ips.json', 'usercache.json', 'server-icon.png'];

    private const int MOST_FILES = 5000;

    private const int MOST_PARTS = 40 * self::MOST_FILES;

    private const int MOST_EXTRAS = 10000;

    private const int MOST_BYTES = 4 * 1024 * 1024 * 1024;

    /**
     * @param list<array{path: string, url: string, size: int, sums: array<string, string>, project: ?string}> $files
     * @param array<string, array{at: int, size: int, crc: string, side?: bool}> $extras by path
     * @param list<string> $skipped what only players need
     * @param list<array{name: string, link: string}> $byhand files their makers do not let anybody else hand out
     * @param array<string, array{title: string, link: ?string}> $mods by project, as far as the pack itself says it
     */
    private function __construct(
        public readonly string $name,
        public readonly string $number,
        public readonly ?string $game,
        public readonly ?string $loader,
        public readonly string $loaderVersion,
        public readonly array $files,
        public readonly array $extras,
        public readonly array $skipped,
        public readonly string $source = 'modrinth',
        public readonly array $byhand = [],
        public readonly array $mods = [],
    ) {}

    /** @param string|null $side the pack its makers offer for servers, when there is one */
    public static function open(string $file, ?string $side = null): self
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new Trouble('pack');
        }
        try {
            if ($zip->locateName('modrinth.index.json') === false && $zip->locateName('manifest.json') !== false) {
                return self::curse($zip, $side);
            }
            $at = $zip->locateName('modrinth.index.json');
            if ($at === false) {
                throw new Trouble('pack');
            }
            $index = self::list($zip, $at);
            if (! is_array($index) || ($index['formatVersion'] ?? null) !== 1 || ($index['game'] ?? null) !== 'minecraft' || ! is_array($index['files'] ?? null) || count($index['files']) > self::MOST_FILES) {
                throw new Trouble('pack');
            }
            [$files, $skipped] = self::files($index['files']);
            $needs = is_array($index['dependencies'] ?? null) ? $index['dependencies'] : [];
            $loader = array_find_key($needs, fn (mixed $version, string|int $name): bool => isset(self::LOADERS[$name]));
            $word = fn (mixed $text): string => mb_substr((string) preg_replace('/[^\w.+ -]/u', '', is_string($text) ? mb_scrub($text) : ''), 0, 80);

            return new self($word($index['name'] ?? ''), $word($index['versionId'] ?? ''), $word($needs['minecraft'] ?? '') ?: null, $loader === null ? null : self::LOADERS[$loader], $loader === null ? '' : $word($needs[$loader]), $files, self::extras($zip, ['overrides/', 'server-overrides/']), $skipped);
        } finally {
            $zip->close();
        }
    }

    /** The list inside a pack. One of 15 MB can hold millions of empty lists, and taking it apart would cost the worker its memory: what no real pack needs is not taken apart. */
    private static function list(ZipArchive $zip, int $at): mixed
    {
        $text = $zip->statIndex($at)['size'] > 16 * 1024 * 1024 ? '' : (string) $zip->getFromIndex($at);

        return substr_count($text, ',') + substr_count($text, '[') + substr_count($text, '{') > self::MOST_PARTS ? null : json_decode($text, true);
    }

    /** CurseForge's list holds only numbers: names, sums and addresses come from CurseForge itself. */
    private static function curse(ZipArchive $zip, ?string $side): self
    {
        $at = $zip->locateName('manifest.json');
        $index = self::list($zip, $at);
        $game = $index['minecraft'] ?? null;
        if (! is_array($index) || ($index['manifestType'] ?? null) !== 'minecraftModpack' || ! is_array($game) || ! is_array($index['files'] ?? null) || count($index['files']) > self::MOST_FILES) {
            throw new Trouble('pack');
        }
        $word = fn (mixed $text): string => mb_substr((string) preg_replace('/[^\w.+ -]/u', '', is_string($text) ? mb_scrub($text) : ''), 0, 80);
        $loaders = array_filter(is_array($game['modLoaders'] ?? null) ? $game['modLoaders'] : [], is_array(...));
        $loader = array_find($loaders, fn (array $one): bool => (bool) ($one['primary'] ?? false)) ?? array_values($loaders)[0] ?? null;
        preg_match('/^(neoforge|forge|fabric|quilt)-(?:loader-)?([\w.+]+)/', (string) ($loader['id'] ?? ''), $found);
        if ($loader !== null && $found === []) {
            throw new Trouble('pack');
        }
        $want = [];
        foreach ($index['files'] as $one) {
            if (is_array($one) && is_int($one['projectID'] ?? null) && is_int($one['fileID'] ?? null)) {
                $want[$one['fileID']] = $one['projectID'];
            }
        }
        [$files, $skipped, $byhand, $mods] = (new CurseForge)->inPack($want);
        $files = self::once($files);
        $folder = is_string($index['overrides'] ?? null) && Names::isPath($index['overrides']) ? $index['overrides'] : 'overrides';
        $extras = self::extras($zip, ["$folder/"]);
        if ($side !== null && ($whole = self::side($side)) !== null) {
            // The makers have packed everything a server needs themselves, also what may not be fetched one by one.
            [$files, $extras, $skipped, $byhand] = [[], $whole, [], []];
        }

        return new self($word($index['name'] ?? ''), $word($index['version'] ?? ''), $word($game['version'] ?? '') ?: null, $found[1] ?? null, $found[2] ?? '', $files, $extras, $skipped, 'curseforge', $byhand, $mods);
    }

    /** A server pack is a whole server folder in a zip, often in one folder more. Null: only a script that fetches the rest. @return array<string, array<string, mixed>>|null */
    private static function side(string $file): ?array
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new Trouble('pack');
        }
        try {
            $top = null;
            for ($at = 0; $at < $zip->numFiles; $at++) {
                $name = (string) $zip->getNameIndex($at, ZipArchive::FL_ENC_RAW);
                if (preg_match('~^((?:[^/]+/)?)mods/[^/]+\.jar$~i', $name, $found) === 1) {
                    $top = $found[1];
                    break;
                }
            }
            if ($top === null) {
                return null;
            }
            $all = array_filter(self::extras($zip, [$top]), fn (string|int $path): bool => preg_match(self::SOFTWARE, (string) $path) !== 1, ARRAY_FILTER_USE_KEY);

            return array_map(fn (array $one): array => $one + ['side' => true], $all);
        } finally {
            $zip->close();
        }
    }

    /** @return array{list<array<string, mixed>>, list<string>} */
    private static function files(array $listed): array
    {
        $files = [];
        $skipped = [];
        foreach ($listed as $one) {
            $path = is_array($one) ? ($one['path'] ?? null) : null;
            if (! is_string($path) || ! Names::isPath($path)) {
                throw new Trouble('pack_path', ['name' => is_string($path) ? mb_substr((string) preg_replace('/\p{C}/u', '?', mb_scrub($path)), 0, 100) : '?']);
            }
            if (($one['env']['server'] ?? 'required') === 'unsupported') {
                $skipped[] = basename($path);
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
            $files[] = ['path' => $path, 'url' => $url, 'size' => max(0, $size), 'sums' => $sums, 'project' => Packed::project($url)];
        }

        return [self::once($files), $skipped];
    }

    /** A file listed twice comes once, as the last one says. Two names that differ in case only would be one file on some machines and two on others. @param list<array<string, mixed>> $files @return list<array<string, mixed>> */
    public static function once(array $files): array
    {
        $found = [];
        foreach ($files as $file) {
            $found[mb_strtolower($file['path'])] = $file;
        }

        return array_values($found);
    }

    public static function isAllowed(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && in_array(strtolower($parts['host'] ?? ''), self::HOSTS, true) && ! isset($parts['user']) && ($parts['port'] ?? 443) === 443;
    }

    /** What is in these folders; the last one wins. @param list<string> $folders @return array<string, array{at: int, size: int, crc: string}> */
    private static function extras(ZipArchive $zip, array $folders): array
    {
        $found = $names = [];
        $bytes = 0;
        foreach ($folders as $folder) {
            for ($at = 0; $at < $zip->numFiles; $at++) {
                $about = $zip->statIndex($at, ZipArchive::FL_ENC_RAW);
                $name = (string) ($about['name'] ?? '');
                if (! str_starts_with($name, $folder) || str_ends_with($name, '/')) {
                    // "overrides\..\x" and "/overrides" are caught here: nothing outside of these folders is ever read.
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
                $found[$path] = ['at' => $at, 'size' => (int) $about['size'], 'crc' => sprintf('%08x', $about['crc'] & 0xFFFFFFFF)];
            }
        }

        return $found;
    }

    /**
     * Copies many small files into a zip of their own, for the node to unpack in one go. Never more than the pack itself said they would be.
     *
     * @param  list<array{path: string, at: int, size: int}>  $files
     */
    public static function gather(string $file, array $files, string $to): void
    {
        $zip = new ZipArchive;
        $new = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true || $new->open($to, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new Trouble('pack');
        }
        try {
            foreach ($files as $one) {
                $in = $zip->getStreamIndex($one['at']);
                $text = $in === false ? false : stream_get_contents($in, $one['size'] + 1);
                if ($text === false || strlen($text) !== $one['size'] || ! $new->addFromString($one['path'], $text, ZipArchive::FL_ENC_UTF_8)) {
                    throw new Trouble('pack');
                }
                fclose($in);
                $new->setCompressionName($one['path'], ZipArchive::CM_DEFLATE, 1);
                $new->setExternalAttributesName($one['path'], ZipArchive::OPSYS_UNIX, 0100644 << 16);
            }
        } finally {
            $zip->close();
            $done = $new->close();
        }
        if (! $done) {
            throw new Trouble('pack');
        }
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
        [$known, $projects] = $this->source !== 'modrinth' || $sums === [] || ! Sources::on('modrinth') ? [[], []] : $this->projects($sums);
        // Nobody else can start a server with them, so they leave before anything is counted.
        // What lies outside of mods, as a resource pack, stops nothing and stays.
        $players = array_values(array_unique([...self::players($known, $projects), ...array_filter(array_map(fn (array $file): ?string => ($file['players'] ?? false) ? $file['sums']['sha1'] ?? null : null, $this->files))]));
        $pack = $this->without($players);
        // Each by name: whoever wants one of them on the server all the same can keep it.
        $named = [];
        foreach ($this->files as $file) {
            if (in_array($file['sums']['sha1'] ?? null, $players, true) && str_starts_with(strtolower($file['path']), 'mods/')) {
                $named[$file['sums']['sha1']] = ['sum' => $file['sums']['sha1'], 'name' => $projects[$known[$file['sums']['sha1']]['project'] ?? '']['title'] ?? $this->mods[$file['project'] ?? '']['title'] ?? basename($file['path'])];
            }
        }
        $left = array_intersect_key($known, array_fill_keys(array_filter(array_map(fn (array $file): ?string => $file['sums']['sha1'] ?? null, $pack->files)), true));

        return ['players' => $players, 'only' => array_values($named), 'skipped' => count($this->skipped), 'skipped_names' => array_slice($this->skipped, 0, 300)] + $pack->summary($change, $setup, $node, array_intersect_key($projects, array_fill_keys(array_column($left, 'project'), true)));
    }

    /** @param array<string, array<string, mixed>> $projects what Modrinth knows of the files, by project @return array<string, mixed> */
    private function summary(Change $change, Setup $setup, Node $node, array $projects): array
    {
        $mods = $this->mods;
        foreach ($projects as $project) {
            if (Sources::blocked($project)) {
                throw new Trouble('blocked', ['name' => $project['title']]);
            }
            $mods[$project['id']] = ['title' => $project['title'], 'link' => $project['link']];
        }
        $before = Packed::current($change->server);
        $base = $before !== null && $before->about['project'] === ($change->about['project'] ?? null) && $before->about['source'] === $this->source ? $before : null;
        $does = $this->compare($base, $node);
        $sizes = array_column($this->files, 'size', 'path') + array_map(fn (array $extra): int => $extra['size'], $this->extras);
        usort($mods, fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));

        return [
            'game' => $this->game, 'loader' => $this->loader, 'loader_version' => $this->loaderVersion, 'number' => $change->about['number'] ?? $this->number,
            'largest' => max([0, ...array_values($sizes)]), 'mods' => count(array_filter(array_keys($sizes), fn (string|int $path): bool => preg_match('~^mods/[^/]+\.jar$~i', (string) $path) === 1)),
            'files' => count($this->files), 'extras' => count($this->extras), 'size' => array_sum(array_intersect_key($sizes, array_flip([...$does['new'], ...$does['replaced'], ...$does['mine']]))),
            'skipped' => count($this->skipped), 'skipped_names' => array_slice($this->skipped, 0, 300),
            'contents' => array_slice(array_values($mods), 0, 500), 'byhand' => $this->byhand,
            'replaced' => count($does['replaced']), 'replaces' => array_slice($does['replaced'], 0, 100), 'left' => $does['left'],
            'from' => $base?->about['number'], 'mine' => array_slice($does['mine'], 0, 200), 'missed' => array_slice($does['missed'], 0, 200), 'same' => count($does['same']),
            'others' => count($this->others($change, $setup, $node)), 'other_names' => array_slice(array_map(basename(...), $this->others($change, $setup, $node)), 0, 200),
            'before' => $before?->about['title'], 'outdated' => count($this->outdated($before, $node)),
        ];
    }

    /** @param list<string> $sums @return array{array<string, array<string, mixed>>, array<string, array<string, mixed>>} the versions by checksum, the projects by number */
    private function projects(array $sums): array
    {
        $modrinth = new Modrinth;
        $known = $modrinth->known($sums);

        return [$known, $known === [] ? [] : $modrinth->projects(array_column($known, 'project'))];
    }

    /**
     * Mods a server cannot start with, by what their own makers say. Many packs write "required" for every file, and one such mod stops the whole server.
     * One that another mod of the pack cannot do without stays.
     *
     * @return list<string> their checksums
     */
    public static function players(array $known, array $projects): array
    {
        $only = array_filter($known, fn (array $one): bool => $projects[$one['project']]['players'] ?? false);
        do {
            $before = count($only);
            $needed = [];
            foreach (array_diff_key($known, $only) as $one) {
                foreach ($one['needs'] as $need) {
                    if ($need['kind'] === 'required') {
                        $needed[] = $need['id'];
                    }
                }
            }
            $only = array_filter($only, fn (array $one): bool => ! in_array($one['project'], $needed, true));
        } while (count($only) < $before);

        return array_map(strval(...), array_keys($only));
    }

    /** The same pack without some of its mods. @param list<string> $sums */
    public function without(array $sums): self
    {
        $away = array_filter($this->files, fn (array $file): bool => str_starts_with(strtolower($file['path']), 'mods/') && in_array($file['sums']['sha1'] ?? null, $sums, true));

        return $away === [] ? $this : new self($this->name, $this->number, $this->game, $this->loader, $this->loaderVersion, array_values(array_diff_key($this->files, $away)), $this->extras,
            [...$this->skipped, ...array_map(basename(...), array_column($away, 'path'))], $this->source, $this->byhand, $this->mods);
    }

    /**
     * Every path of the pack in one of these lists. With the version that is on the server as the base, three things are held against each other:
     * what the pack brought then, what it brings now, and what is there.
     *
     * new: comes. replaced: there and overwritten. left: belongs to the owner of the server. same: the pack brings nothing new for it.
     * mine: changed by both; the person decides. missed: taken off or switched off by the person, and stays so.
     *
     * @return array{new: list<string>, replaced: list<string>, left: list<string>, same: list<string>, mine: list<string>, missed: list<string>}
     */
    public function compare(?Packed $base, Node $node): array
    {
        $found = ['new' => [], 'replaced' => [], 'left' => [], 'same' => [], 'mine' => [], 'missed' => []];
        $was = $base?->files ?? [];
        // A mod is the same one under its next file name.
        $projects = [];
        foreach ($was as $path => $file) {
            if ($file['project'] !== null) {
                $projects[$file['project']] = (string) $path;
            }
        }
        foreach ($this->sums() as $path => [$sum, $project]) {
            $path = (string) $path;
            $there = $node->stat($path);
            $old = $was[$path] ?? null;
            $gone = $old === null && $project !== null ? $projects[$project] ?? null : null;
            $list = match (true) {
                $this->isOwn($path, $node) => 'left',
                $gone !== null && $node->stat($gone) === null => 'missed',
                $old === null => $there === null ? 'new' : 'replaced',
                $there === null => 'missed',
                $old['sum'] !== null && $old['sum'] === $sum => 'same',
                Packed::untouched($old, $there) === true => 'replaced',
                // Mods from before we wrote it down are what the pack brought; of settings nobody knows.
                Packed::untouched($old, $there) === null && $old['put'] => 'replaced',
                default => 'mine',
            };
            $found[$list][] = $path;
        }

        return $found;
    }

    /** @return array<string, array{string, ?string}> sum and project by path */
    private function sums(): array
    {
        $all = [];
        foreach ($this->files as $file) {
            $all[$file['path']] = [$file['sums']['sha1'] ?? array_values($file['sums'])[0] ?? '', $file['project']];
        }
        foreach ($this->extras as $path => $extra) {
            $all[$path] = ["crc:{$extra['crc']}", null];
        }

        return $all;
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
        $before = array_fill_keys(array_map(strval(...), array_keys(Packed::current($change->server)?->files ?? [])), true);

        return array_values(array_filter(array_column(array_filter((new Shelf($change->server, $setup, $node))->all(), fn (array $one): bool => $one['type'] === 'mod' && ! $one['off']), 'path'), fn (string $path): bool => ! isset($mine[$path]) && ! isset($before[$path])));
    }

    /** Downloads of the pack before that the new one no longer has. Its settings stay. @return list<string> */
    private function outdated(?Packed $before, Node $node): array
    {
        $mine = $this->mine();

        return array_values(array_filter(array_map(strval(...), array_keys(array_filter($before?->files ?? [], fn (array $file, string|int $path): bool => $file['put'] || str_ends_with(strtolower((string) $path), '.jar'), ARRAY_FILTER_USE_BOTH))), fn (string $path): bool => ! isset($mine[$path]) && $node->stat($path) !== null));
    }

    /** @return array<string, true> every path of this pack, letter by letter: an old "Mod.jar" beside a new "mod.jar" has to go */
    private function mine(): array
    {
        return array_fill_keys(array_map(strval(...), array_keys($this->sums())), true);
    }

    /**
     * The whole way: the server off, a backup, what only the old software loads put aside, the other software, the files, a note of what came, a start.
     *
     * @param  array{aside: bool, backup: bool, start: bool, theirs: bool, want: array<string, mixed>|null, folders: list<string>, running: bool}  $agreed
     * @return list<array{act: string, path: string, data: array<string, mixed>}>
     */
    public function steps(Change $change, Setup $setup, Node $node, array $agreed): array
    {
        $before = Packed::current($change->server);
        $base = $before !== null && $before->about['project'] === ($change->about['project'] ?? null) && $before->about['source'] === $this->source ? $before : null;
        $does = $this->compare($base, $node);
        $take = array_fill_keys([...$does['new'], ...$does['replaced'], ...($agreed['theirs'] ? $does['mine'] : [])], true);
        $steps = [['act' => 'stop', 'path' => '', 'data' => []]];
        if ($agreed['backup']) {
            $steps[] = ['act' => 'backup', 'path' => '', 'data' => ['name' => "Before {$change->about['title']}"]];
        }
        foreach ($agreed['folders'] as $folder) {
            $steps[] = ['act' => 'rename', 'path' => $folder, 'data' => ['to' => "{$folder}_before_{$change->id}", 'folder' => true]];
        }
        if ($agreed['want'] !== null) {
            $steps[] = ['act' => 'software', 'path' => '', 'data' => ['want' => $agreed['want']]];
        }
        $moved = fn (string $path): bool => in_array(explode('/', $path)[0], $agreed['folders'], true);
        foreach ([...$this->outdated($before, $node), ...($agreed['aside'] ? $this->others($change, $setup, $node) : [])] as $path) {
            if (! $moved($path)) {
                $steps[] = ['act' => 'aside', 'path' => $path, 'data' => []];
            }
        }
        $extras = array_fill_keys(array_map(fn (string|int $path): string => mb_strtolower((string) $path), array_keys($this->extras)), true);
        $old = fn (string $path): array => ! $moved($path) && $node->stat($path) !== null ? [$path] : [];
        foreach ($this->files as $file) {
            // With the folder put aside as a whole, everything of the pack has to come.
            if (! isset($extras[mb_strtolower($file['path'])]) && (isset($take[$file['path']]) || $moved($file['path']))) {
                $steps[] = ['act' => 'put', 'path' => $file['path'], 'data' => ['title' => basename($file['path']), 'url' => $file['url'], 'size' => $file['size'], 'sums' => $file['sums'], 'pack' => $this->source, 'old' => $old($file['path']), 'origin' => null]];
            }
        }
        foreach ($this->extras as $path => $extra) {
            $path = (string) $path;
            if (isset($take[$path]) || $moved($path)) {
                $steps[] = ['act' => 'entry', 'path' => $path, 'data' => ['title' => basename($path)] + $extra + ['old' => $old($path), 'origin' => null]];
            }
        }
        $steps[] = ['act' => 'book', 'path' => '', 'data' => []];
        if ($agreed['start']) {
            $steps[] = ['act' => 'start', 'path' => '', 'data' => []];
        }

        return $steps;
    }

    /** What the pack brought, as it lies there now, and what it would have brought where the person's own stays. @return array<string, array<string, mixed>> */
    public function brought(Change $change, ?Packed $before, Node $node): array
    {
        $came = array_fill_keys($change->steps()->whereIn('act', ['put', 'entry'])->pluck('path')->all(), true);
        $files = [];
        $was = $before?->files ?? []; // read from its JSON once, not for each file
        foreach ($this->sums() as $path => [$sum, $project]) {
            $there = $node->stat((string) $path);
            $old = $was[$path] ?? null;
            $mine = isset($came[$path]) && $there !== null;
            $files[$path] = ['sum' => $sum, 'size' => $mine ? $there['size'] : $old['size'] ?? -1, 'modified' => $mine ? $there['modified'] : $old['modified'] ?? '', 'project' => $project, 'put' => ! str_starts_with($sum, 'crc:')];
        }

        return $files;
    }
}
