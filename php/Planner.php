<?php

declare(strict_types=1);

namespace Market;

use Market\Sources\Sources;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/**
 * Works out what an installation means before anything happens: which files, what they need, what they replace, what does not fit.
 * The browser only names projects and versions. Addresses, names and checksums always come from the source, here.
 */
final class Planner
{
    private const int MOST = 40;

    /** @var array<string, array<string, mixed>> by source:project */
    private array $items = [];

    /** @var list<array<string, mixed>> */
    private array $offers = [];

    /** @var list<array{code: string, values: array<string, string>, link: ?string}> */
    private array $remarks = [];

    /** @var array<string, array<string, mixed>> what is there now, by source:project */
    private array $here = [];

    /** @var list<array{key: string, title: string}> mods only players need, left out unless a person keeps them */
    private array $only = [];

    /** @var list<string> to be fetched once more in the version that is there */
    private array $again = [];

    /** @var list<string> those the person keeps, as source:project */
    private array $keep = [];

    /** @var list<array<string, mixed>> */
    private readonly array $files;

    public function __construct(private readonly Server $server, private readonly Setup $setup, private readonly Node $node, Shelf $shelf)
    {
        $this->files = $shelf->all();
        foreach ($this->files as $file) {
            // The same data pack in another world is another one.
            if ($file['origin'] !== null && in_array(Node::parent($file['path']), $shelf->folders(), true)) {
                $this->here[$file['origin']['source'].':'.$file['origin']['project']] = $file;
            }
        }
    }

    /**
     * @param  list<array{source: string, project: string, version?: string|null, type: string}>  $wanted
     * @param  list<string>  $keep  mods only players need that are wanted all the same, as source:project
     * @return array{items: list<array<string, mixed>>, offers: list<array<string, mixed>>, remarks: list<array<string, mixed>>, size: int, key: string}
     */
    public function plan(array $wanted, array $keep = []): array
    {
        $this->keep = $keep;
        foreach ($wanted as $one) {
            if ($one['again'] ?? false) {
                $this->again[] = $one['source'].':'.$one['project'];
            }
        }
        foreach ($wanted as $one) {
            $this->add($one['source'], $one['project'], $one['version'] ?? null, $one['type'], null, 0);
        }
        $items = array_values($this->items);
        $names = array_count_values(array_map(strtolower(...), array_column($items, 'path')));
        foreach ($items as $item) {
            if ($names[strtolower($item['path'])] > 1) {
                throw new Trouble('twice', ['name' => basename($item['path'])]);
            }
        }
        $this->offers = array_values(array_filter($this->offers, fn (array $one): bool => ! isset($this->items[$one['source'].':'.$one['project']])));
        $most = (int) Extensions::settings('market')->get('limit', 0);
        $more = count(array_filter($items, fn (array $item): bool => $item['does'] === 'install' && $item['type'] !== 'resourcepack'));
        if ($most > 0 && $more > 0 && count($this->files) + $more > $most) {
            throw new Trouble('limit', ['count' => $most]);
        }

        return ['items' => $items, 'offers' => $this->offers, 'remarks' => $this->remarks, 'only' => $this->only, 'size' => array_sum(array_map(fn (array $item): int => $item['does'] === 'same' ? 0 : $item['file']['size'], $items)),
            'key' => hash('sha256', (string) json_encode(array_map(fn (array $item): array => [$item['source'], $item['project'], $item['version'], $item['path'], $item['does'], $item['there'], $item['old']], $items)))];
    }

    private function add(string $source, string $project, ?string $version, string $type, ?string $for, int $depth): void
    {
        if (count($this->items) >= self::MOST || $depth > 5) {
            throw new Trouble('many');
        }
        if (isset($this->items["$source:$project"])) {
            return;
        }
        $from = Sources::get($source);
        Limits::check($this->server, $source, $type);
        if (! in_array($type, $from->types($this->setup), true)) {
            throw new Trouble('kind');
        }
        if (! $this->setup->can($type)) {
            throw new Trouble("needs_$type", ['software' => $this->setup->about()['label']]);
        }
        $about = $from->project($project);
        $key = $source.':'.$about['id'];
        if (isset($this->items[$key])) {
            return;
        }
        if (Sources::blocked($about)) {
            throw new Trouble('blocked', ['name' => $about['title']], 403);
        }
        $here = $this->here[$key] ?? null;
        if ($for !== null && $here !== null && ! $here['off']) {
            return; // needed and already there: whether it gets updated is a decision of its own
        }
        // What is on the server already, or what another mod cannot do without, is not questioned.
        if ($for === null && $here === null && $type === 'mod' && ($about['players'] ?? false)) {
            $this->only[] = ['key' => $key, 'title' => $about['title']];
            if (! in_array($key, $this->keep, true)) {
                return;
            }
        }
        if ($version === null) {
            $best = Shelf::best($from->versions($about['id'], $this->setup, $type, true));
            if ($best === null) {
                $this->remark($for === null ? 'nothing' : 'needs_nothing', ['name' => $about['title'], 'for' => (string) $for], $about['link']);

                return;
            }
            $version = $best['id'];
        }
        $picked = $from->version($about['id'], $version, $this->setup, $type);
        if ($picked['away'] !== null || $picked['file'] === null) {
            $this->remark($for === null ? 'away' : 'needs_away', ['name' => $about['title'], 'for' => (string) $for], Page::open($picked['away']) ?? $about['link']);

            return;
        }
        $fits = $this->setup->fits($picked, $type);
        if ($fits !== 'yes') {
            $this->remark("fits_$fits", ['name' => $about['title'], 'version' => $picked['number'], 'game' => (string) $this->setup->game, 'software' => $this->setup->about()['label'], 'made' => implode(', ', $fits === 'software' ? $picked['loaders'] : array_slice(array_reverse($picked['games']), 0, 3))], null);
        }
        if ($picked['channel'] !== 'release') {
            $this->remark('early', ['name' => $about['title'], 'version' => $picked['number']], null);
        }
        $this->items[$key] = $this->item($about, $picked, $type, $here, $for);

        foreach ($picked['needs'] as $need) {
            $this->need($need, $about['title'], $type, $depth);
        }
    }

    /** Only when both sides say from when they are. */
    private static function isOlder(string $date, string $than): bool
    {
        [$date, $than] = [strtotime($date), strtotime($than)];

        return $date !== false && $than !== false && $date < $than;
    }

    /** @return array<string, mixed> */
    private function item(array $about, array $picked, string $type, ?array $here, ?string $for): array
    {
        $file = $picked['file'];
        Limits::size($this->server, (int) $file['size'], $about['title']);
        if ($file['size'] > Shelf::limit()) {
            throw new Trouble('large', ['name' => $file['name']]);
        }
        $item = [
            'source' => $about['source'], 'project' => $about['id'], 'title' => $about['title'], 'icon' => $about['icon'], 'link' => $about['link'], 'type' => $type, 'for' => $for,
            'version' => $picked['id'], 'number' => $picked['number'], 'file' => $file, 'checked' => $file['sums'] !== [], 'origin' => Shelf::origin($about, $picked, $type), 'there' => null, 'older' => false, 'old' => [],
        ];
        if ($type === 'resourcepack') {
            // No file on the server: the players' games fetch it from the address in server.properties.
            $set = Properties::read($this->node->text('server.properties') ?? '')['resource-pack'] ?? '';

            return $item + ['path' => 'server.properties#resource-pack', 'does' => $set === $file['url'] ? 'same' : ($set === '' ? 'install' : 'update'), 'was' => null];
        }
        $name = Names::file($file['name']);
        if (! ($file['unpack'] ?? false)) {
            $ending = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (! in_array($ending, $this->setup->software === 'rust' ? ['cs'] : ['plugin' => ['jar'], 'mod' => ['jar'], 'datapack' => ['zip']][$type], true)) {
                throw new Trouble('ending', ['name' => $name]);
            }
        }
        $path = $this->setup->folderFor($type)."/$name";
        if ($here !== null) {
            $same = $here['origin']['version'] === $picked['id'];
            $keep = $same && ! $here['off'] && ! in_array($about['source'].':'.$about['id'], $this->again, true);

            return ['path' => $keep ? $here['path'] : $path, 'does' => $keep ? 'same' : ($same && $here['off'] ? 'install' : 'update'), 'was' => $here['origin']['number'], 'older' => ! $same && self::isOlder($picked['date'], $here['origin']['date'] ?? ''), 'old' => $keep ? [] : [$here['path']], 'there' => $here['path'] !== $path && $this->node->stat($path) !== null ? $name : null] + $item;
        }
        $twin = array_find($this->files, fn (array $one): bool => $one['path'] !== $path && $one['origin'] === null && $one['type'] === $type && Names::stem($one['name']) === Names::stem($name));
        if ($twin !== null) {
            $this->remark('twin', ['name' => $about['title'], 'file' => $twin['name']], null);
        }

        return ['path' => $path, 'does' => 'install', 'was' => null, 'there' => $this->node->stat($path) !== null ? $name : null] + $item;
    }

    private function need(array $need, string $for, string $type, int $depth): void
    {
        if ($need['kind'] === 'inside') {
            return;
        }
        $id = $need['id'];
        if ($id === null && $need['version'] !== null) {
            $id = Sources::get($need['source'])->version('', $need['version'], $this->setup, $type)['project'];
        }
        if ($id === null) {
            if ($need['kind'] === 'required' && ! ($need['title'] === 'BepInEx' && $this->node->stat('BepInEx') !== null)) {
                $this->remark('needs_away', ['name' => $need['title'], 'for' => $for], Page::link($need['link']));
            }

            return;
        }
        $key = "{$need['source']}:$id";
        if ($need['kind'] === 'clash') {
            if (isset($this->here[$key]) && ! $this->here[$key]['off']) {
                $this->remark('clash', ['name' => $for, 'other' => $this->here[$key]['origin']['title']], null);
            }

            return;
        }
        if ($need['kind'] === 'required') {
            try {
                // The version the author names is taken when it fits; otherwise the newest one that does.
                $named = $need['version'] === null ? null : Sources::get($need['source'])->version($id, $need['version'], $this->setup, $type);
                $this->add($need['source'], $id, $named !== null && $this->setup->fits($named, $type) === 'yes' ? $need['version'] : null, $type, $for, $depth + 1);
            } catch (Trouble $trouble) {
                if (! in_array($trouble->why, ['gone', 'blocked'], true)) {
                    throw $trouble;
                }
                $this->remark('needs_gone', ['name' => $need['title'] ?: $id, 'for' => $for], null);
            }

            return;
        }
        if ($depth === 0 && ! isset($this->here[$key]) && count($this->offers) < 6 && ! in_array($id, array_column($this->offers, 'project'), true)) {
            try {
                $about = Sources::get($need['source'])->project($id);
                if (! Sources::blocked($about) && ! $about['away'] && Sources::get($need['source'])->versions($about['id'], $this->setup, $type, true) !== []) {
                    $this->offers[] = ['source' => $need['source'], 'project' => $about['id'], 'title' => $about['title'], 'text' => $about['text'], 'icon' => $about['icon'], 'type' => $type, 'for' => $for];
                }
            } catch (Trouble) {
                // An offer that cannot be read is no offer.
            }
        }
    }

    private function remark(string $code, array $values, ?string $link): void
    {
        $this->remarks[] = ['code' => $code, 'values' => $values, 'link' => $link];
    }

    /**
     * @param  array{items: list<array<string, mixed>>}  $plan
     * @param  list<string>  $agreed  names of files that may be replaced
     * @return list<array{act: string, path: string, data: array<string, mixed>}>
     */
    public static function steps(array $plan, array $agreed): array
    {
        $steps = [];
        foreach ($plan['items'] as $item) {
            if ($item['does'] === 'same') {
                continue;
            }
            if ($item['there'] !== null && ! in_array($item['there'], $agreed, true)) {
                throw new Trouble('there', ['name' => $item['there']], 409);
            }
            if ($item['type'] === 'resourcepack') {
                $steps[] = ['act' => 'lines', 'path' => 'server.properties', 'data' => ['set' => ['resource-pack' => $item['file']['url'], 'resource-pack-sha1' => $item['file']['sums']['sha1'] ?? '', 'resource-pack-id' => null], 'title' => $item['title']]];
                continue;
            }
            $steps[] = [
                'act' => ($item['file']['unpack'] ?? false) ? 'unpack' : 'put', 'path' => $item['path'],
                'data' => ['title' => $item['title'], 'url' => $item['file']['url'], 'size' => $item['file']['size'], 'sums' => $item['file']['sums'], 'type' => $item['type'], 'source' => $item['source'],
                    'old' => array_values(array_unique([...$item['old'], ...($item['there'] !== null ? [$item['path']] : [])])), 'origin' => $item['origin']],
            ];
        }

        return $steps;
    }
}
