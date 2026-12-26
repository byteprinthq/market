<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/**
 * The packs of a Bedrock Dedicated Server. They lie in behavior_packs and resource_packs; which of them a world loads stands in
 * world_behavior_packs.json and world_resource_packs.json of the world, the first one on top of the others.
 */
final class Addons
{
    /** Archives that were sent and not read yet: folder => [server, time]. */
    public const string SENT = 'market:sent';

    public const array FOLDERS = ['behavior' => 'behavior_packs', 'resource' => 'resource_packs'];

    /** The experiment "Beta APIs", and the two notes the game sets with every experiment. */
    public const array BETA = ['gametest' => 1, 'experiments_ever_used' => 1, 'saved_with_toggled_experiments' => 1];

    /** What comes with the server itself. */
    private const string MOJANG = '/^(vanilla(_base|_\d[\d.]*)?|chemistry(_\d[\d.]*)?|editor(-\w+)?|experimental_\w+|offhand_parity|server(_\w+)?_library)$/iD';

    private const int MOST = 150;

    /** @var list<array<string, mixed>>|null */
    private ?array $packs = null;

    public function __construct(private readonly Server $server, private readonly Node $node) {}

    /** @return list<string> the world that is played first */
    public function worlds(): array
    {
        $active = Properties::read($this->node->text('server.properties') ?? '')['level-name'] ?? 'Bedrock level';
        $found = [];
        foreach (array_slice($this->node->folder('worlds'), 0, 40) as $name => $one) {
            $name = (string) $name;
            // Copies that Versions has put aside are no worlds to work on.
            if ($one['folder'] && Names::isPath($name) && ! preg_match('/_(before|after)_\d+$/', $name) && $this->node->stat("worlds/$name/level.dat") !== null) {
                $found[] = $name;
            }
        }
        usort($found, fn (string $a, string $b): int => [$b === $active, $a] <=> [$a === $active, $b]);

        return $found;
    }

    /** Every pack that did not come with the server. @return list<array<string, mixed>> */
    public function packs(): array
    {
        if ($this->packs !== null) {
            return $this->packs;
        }
        $places = [];
        foreach (self::FOLDERS as $type => $folder) {
            $places[] = [$folder, $type, null];
        }
        foreach ($this->worlds() as $world) {
            foreach (self::FOLDERS as $type => $folder) {
                $this->node->stat("worlds/$world/$folder") === null || $places[] = ["worlds/$world/$folder", $type, $world];
            }
        }
        $found = [];
        foreach ($places as [$folder, $type, $world]) {
            foreach ($this->node->folder($folder) as $name => $one) {
                $name = (string) $name;
                if (! $one['folder'] || preg_match(self::MOJANG, $name) || count($found) >= self::MOST) {
                    continue;
                }
                $about = $this->about("$folder/$name", $one['modified']);
                $found[] = ['path' => "$folder/$name", 'folder' => $name, 'world' => $world, 'broken' => $about === null, 'twice' => false] + ($about ?? ['id' => null, 'version' => '', 'name' => $name, 'text' => '', 'min' => '', 'script' => false, 'beta' => false, 'needs' => []]) + ['type' => $type];
            }
        }
        $seen = [];
        foreach ($found as $at => $one) {
            $key = "{$one['type']} {$one['id']} {$one['world']}";
            $found[$at]['twice'] = $one['id'] !== null && isset($seen[$key]);
            $seen[$key] = true;
        }

        return $this->packs = $found;
    }

    /** The manifest as long as the folder is the same; asking for a hundred of them takes a while. @return array<string, mixed>|null */
    private function about(string $path, string $modified): ?array
    {
        $key = 'market:addon:'.sha1("{$this->server->id} $path $modified");
        $known = Cache::get($key);
        if (is_array($known)) {
            return $known['about'];
        }
        $text = $this->node->text("$path/manifest.json");
        $about = $text === null ? null : AddonPack::manifest($text);
        if ($about !== null && str_contains($about['name'], 'pack.name')) {
            $words = $this->node->stat("$path/texts") === null ? '' : ($this->node->text("$path/texts/en_US.lang", 1024 * 1024) ?? '');
            $about['name'] = ($word = AddonPack::said($words, 'pack.name')) !== null ? mb_substr(trim((string) preg_replace('/\x{00A7}.|\p{C}/u', '', mb_scrub($word))), 0, 200) : basename($path);
            $about['text'] = $about['text'] === 'pack.description' ? '' : $about['text'];
        }
        $about === null || $about['name'] !== '' || $about['name'] = basename($path);
        Cache::put($key, ['about' => $about === null ? null : array_diff_key($about, ['type' => 1])], 900);

        return $about === null ? null : array_diff_key($about, ['type' => 1]);
    }

    /** @return list<array{id: string, version: string, entry: array<string, mixed>}> the first one lies on top; entry: as it stands there, with what only its author knows */
    public function stack(string $world, string $type): array
    {
        $said = json_decode(AddonPack::plain($this->node->text(self::file($world, $type)) ?? ''), true, 16);
        $found = [];
        foreach (is_array($said) ? $said : [] as $one) {
            if (is_array($one) && is_string($one['pack_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/iD', $one['pack_id'])) {
                $found[] = ['id' => strtolower($one['pack_id']), 'version' => AddonPack::version($one['version'] ?? null), 'entry' => $one];
            }
        }

        return $found;
    }

    private static function file(string $world, string $type): string
    {
        return "worlds/$world/world_".self::FOLDERS[$type].'.json';
    }

    /** An entry that was there keeps everything about it, as the part of a pack that was chosen (subpack); only another version is written. @param list<array{id: string, version: string, entry?: array<string, mixed>}> $stack */
    public static function write(array $stack): string
    {
        $all = array_map(fn (array $one): array => isset($one['entry']) && AddonPack::version($one['entry']['version'] ?? null) === $one['version'] ? $one['entry']
            : ['pack_id' => $one['id'], 'version' => preg_match('/^\d+\.\d+\.\d+$/D', $one['version']) ? array_map(intval(...), explode('.', $one['version'])) : $one['version']] + ($one['entry'] ?? []), $stack);

        return json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /** The step that writes a list. One that nobody can read is not replaced: what stands in it would be gone. @param list<array<string, mixed>> $stack @return array<string, mixed> */
    private function rewrite(string $world, string $type, array $stack): array
    {
        $file = self::file($world, $type);
        $text = $this->node->text($file);
        $said = $text === null || trim($text) === '' ? [] : json_decode(AddonPack::plain($text), true, 16);
        if (! is_array($said) || ! array_is_list($said) || ($text === null && $this->node->stat($file) !== null)) {
            throw new Trouble('addon_list', ['name' => basename($file)]);
        }

        return self::step('stack', $file, ['set' => self::write($stack)]);
    }

    public function beta(string $world): bool
    {
        return (Level::experiments($this->node->text("worlds/$world/level.dat", 4 * 1024 * 1024) ?? '')['gametest'] ?? 0) === 1;
    }

    /** @return array<string, mixed> */
    public function show(?string $world): array
    {
        $worlds = $this->worlds();
        $world = $world !== null && in_array($world, $worlds, true) ? $world : ($worlds[0] ?? null);
        $packs = array_values(array_filter($this->packs(), fn (array $one): bool => $one['world'] === null || $one['world'] === $world));
        $lines = Properties::read($this->node->text('server.properties') ?? '');
        $stacks = $world === null ? ['behavior' => [], 'resource' => []] : ['behavior' => $this->stack($world, 'behavior'), 'resource' => $this->stack($world, 'resource')];

        // With more packs than are looked at, nobody can say which one is missing.
        $more = count($this->packs()) >= self::MOST;

        return [
            'worlds' => $worlds, 'world' => $world, 'played' => ($worlds[0] ?? null) === ($lines['level-name'] ?? 'Bedrock level') ? $worlds[0] ?? null : null,
            'packs' => $packs, 'more' => $more, 'on' => array_map(fn (array $stack): array => array_column($stack, 'id'), $stacks),
            // Named by the world, but not there: the server leaves them out without a word to anybody.
            'lost' => $more ? [] : array_merge(...array_map(fn (string $type): array => array_values(array_map(fn (array $one): array => ['id' => $one['id'], 'type' => $type], array_filter($stacks[$type], fn (array $one): bool => ! array_any($packs, fn (array $pack): bool => $pack['type'] === $type && $pack['id'] === $one['id'])))), array_keys($stacks))),
            'required' => ($lines['texturepack-required'] ?? 'false') === 'true', 'beta' => $world !== null && $this->beta($world),
        ];
    }

    /** What the packs of an archive mean for this server. @param list<array<string, mixed>> $new @return list<array<string, mixed>> */
    public function compare(array $new): array
    {
        $game = Setup::of($this->server, $this->node)->game;
        $ids = array_merge(array_column($new, 'id'), array_column($this->packs(), 'id'));

        return array_map(function (array $one) use ($game, $ids): array {
            $here = $this->here($one);

            return array_diff_key($one, ['needs' => 1]) + [
                'here' => $here === null ? null : $here['version'], 'older' => $here !== null && version_compare($one['version'], $here['version'], '<'),
                'fits' => isset(self::FOLDERS[$one['type']]), 'newer' => $game !== null && $one['min'] !== '' && version_compare($one['min'], $game, '>'),
                'needs' => array_values(array_filter($one['needs'], fn (array $need): bool => ! in_array($need['id'], $ids, true))),
            ];
        }, $new);
    }

    /** @param array<string, mixed> $new @return array<string, mixed>|null */
    private function here(array $new): ?array
    {
        return array_find($this->packs(), fn (array $one): bool => $one['type'] === $new['type'] && $one['id'] === $new['id'] && ! $one['twice']);
    }

    /**
     * @param  list<array<string, mixed>>  $new  the packs of the archive
     * @param  array{packs: list<string>, world: ?string, beta: bool, start: bool, running: bool}  $agreed
     * @return list<array{act: string, path: string, data: array<string, mixed>}>
     */
    public function steps(array $new, array $agreed): array
    {
        $steps = $agreed['running'] && $agreed['start'] ? [self::step('stop')] : [];
        $taken = $stacks = [];
        $worlds = $this->worlds();
        foreach ($new as $one) {
            if (! in_array($one['key'], $agreed['packs'], true) || ! isset(self::FOLDERS[$one['type']])) {
                continue;
            }
            $here = $this->here($one);
            $path = $here['path'] ?? $this->place($one, $taken);
            $taken[strtolower($path)] = true;
            $steps[] = self::step('addon', $path, ['key' => $one['key'], 'title' => $one['name'], 'old' => $here === null ? [] : [$path]]);
            foreach ($worlds as $world) {
                $stack = $stacks[$world][$one['type']] ?? $this->stack($world, $one['type']);
                $at = array_find_key($stack, fn (array $in): bool => $in['id'] === $one['id']);
                if ($at !== null) {
                    // A world names the version as well, and only loads that one.
                    $stack[$at]['version'] = $one['version'];
                } elseif ($world === $agreed['world']) {
                    array_unshift($stack, ['id' => $one['id'], 'version' => $one['version']]);
                } else {
                    continue;
                }
                $stacks[$world][$one['type']] = $stack;
            }
        }
        foreach ($stacks as $world => $types) {
            foreach ($types as $type => $stack) {
                $steps[] = $this->rewrite((string) $world, $type, $stack);
            }
        }
        if ($agreed['beta'] && $agreed['world'] !== null) {
            $steps[] = self::step('level', "worlds/{$agreed['world']}/level.dat", ['set' => self::BETA]);
        }
        if ($agreed['start']) {
            $steps[] = self::step('start');
        }

        return $steps;
    }

    /** A folder of its own, named after the pack. @param array<string, bool> $taken */
    private function place(array $one, array $taken): string
    {
        $folder = self::FOLDERS[$one['type']];
        $name = trim(mb_substr((string) preg_replace('/[^A-Za-z0-9]+/', '_', $one['name']), 0, 40), '_') ?: 'pack';
        $name = preg_match(self::MOJANG, $name) ? "{$name}_pack" : $name;
        for ($count = 1, $path = "$folder/$name"; isset($taken[strtolower($path)]) || $this->node->stat($path) !== null; $path = "$folder/{$name}_".++$count);

        return $path;
    }

    /**
     * @param  array{world: string, behavior: list<string>, resource: list<string>, required: bool, beta: bool}  $want  the ids in order
     * @return list<array{act: string, path: string, data: array<string, mixed>}> only what is different
     */
    public function change(array $want): array
    {
        $steps = [];
        foreach (array_keys(self::FOLDERS) as $type) {
            $now = $this->stack($want['world'], $type);
            $packs = array_column(array_filter($this->packs(), fn (array $one): bool => $one['type'] === $type && $one['id'] !== null && in_array($one['world'], [null, $want['world']], true)), null, 'id');
            $known = array_column($now, null, 'id');
            // One that is on already may stay on, also when it is not among the packs that were looked at.
            $stack = array_map(fn (string $id): array => ['id' => $id, 'version' => $packs[$id]['version'] ?? $known[$id]['version'] ?? throw new Trouble('missing', ['name' => $id], 404)] + (isset($known[$id]) ? ['entry' => $known[$id]['entry']] : []), $want[$type]);
            if ($stack !== $now) {
                $steps[] = $this->rewrite($want['world'], $type, $stack);
            }
        }
        if ($want['required'] !== ((Properties::read($this->node->text('server.properties') ?? '')['texturepack-required'] ?? 'false') === 'true')) {
            $steps[] = self::step('lines', 'server.properties', ['set' => ['texturepack-required' => $want['required'] ? 'true' : 'false']]);
        }
        if ($want['beta'] !== $this->beta($want['world'])) {
            $steps[] = self::step('level', "worlds/{$want['world']}/level.dat", ['set' => $want['beta'] ? self::BETA : ['gametest' => 0]]);
        }

        return $steps;
    }

    /** Takes packs away, also out of the lists of every world. @param list<array<string, mixed>> $packs */
    public function without(array $packs): array
    {
        $steps = array_map(fn (array $one): array => self::step('aside', $one['path']), $packs);
        $gone = array_column($packs, 'path');
        foreach ($this->worlds() as $world) {
            foreach (array_keys(self::FOLDERS) as $type) {
                $stack = $this->stack($world, $type);
                // The same pack may lie in another folder still.
                $left = array_values(array_filter($stack, fn (array $in): bool => ! array_any($packs, fn (array $one): bool => $one['type'] === $type && $one['id'] === $in['id'] && in_array($one['world'], [null, $world], true))
                    || array_any($this->packs(), fn (array $one): bool => $one['type'] === $type && $one['id'] === $in['id'] && ! in_array($one['path'], $gone, true) && in_array($one['world'], [null, $world], true))));
                $left === $stack || $steps[] = $this->rewrite($world, $type, $left);
            }
        }

        return $steps;
    }

    /** @param array<string, mixed> $data @return array{act: string, path: string, data: array<string, mixed>} */
    public static function step(string $act, string $path = '', array $data = []): array
    {
        return ['act' => $act, 'path' => $path, 'data' => $data];
    }
}
