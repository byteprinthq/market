<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Market\Sources\Modrinth;
use Market\Sources\Source;
use Market\Sources\Sources;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;

/** Everything that only looks: what the server is, what there is for it, and what one project says about itself. */
final class BrowseController
{
    /** What a list can be asked for, besides source and kind. */
    private const array WANTED = ['q' => ['nullable', 'string', 'max:100'], 'sort' => ['nullable', 'string', 'in:relevance,downloads,followers,updated,newest'], 'game' => ['nullable', 'string', 'regex:/^\d{1,2}\.\d{1,2}(\.\d{1,2})?$/D'], 'loader' => ['nullable', 'string', 'in:fabric,forge,neoforge,quilt'], 'tag' => ['nullable', 'string', 'regex:/^[a-z0-9_+-]{1,40}$/D'], 'fitting' => ['nullable', 'boolean'], 'both' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1', 'max:500']];

    /** Asked by the menu of every server, so it neither asks the node nor anybody else. */
    public function here(Request $request, Server $server): JsonResponse
    {
        return new JsonResponse(['here' => Guard::can($request, $server, 'view') && Setup::concerns($server)]);
    }

    public function start(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');
        $setup = Setup::soon($server);
        $running = Change::query()->where('server_id', $server->id)->whereIn('status', [...Change::BUSY, 'review'])->latest('id')->first();

        // What fits this server's software but the plan leaves out: said on the page, never just missing.
        $all = Sources::for($setup);
        $offered = Limits::offered($server, $all);

        return new JsonResponse([
            'barred' => [
                'kinds' => array_values(array_diff($setup->types(), Limits::kinds($server))),
                'sources' => array_values(array_column(array_filter($all, fn (array $one): bool => ! in_array($one['id'], Limits::sources($server), true)), 'name')),
            ],
            'setup' => ['types' => array_values(array_intersect($setup->types(), Limits::kinds($server)))] + $setup->toArray(), 'sources' => $offered, 'left' => Sources::left($setup),
            'up_to' => Limits::mb($server),
            'can' => array_combine($all = ['install', 'manage', 'packs', 'crossplay'], array_map(fn (string $what): bool => Guard::can($request, $server, $what), $all)) + ['restart' => $request->user()->can('control.start', $server) && $request->user()->can('control.stop', $server), 'backup' => $request->user()->can('backup.create', $server) && $server->backup_limit > 0],
            // Which tabs there are besides the lists: crossplay stays where it was put, also when the plan leaves it out by now.
            'crossplay' => Geyser::platform($setup->software) !== null && (in_array('crossplay', Limits::kinds($server), true) || Crossplay::of($server) !== null),
            'change' => $running?->uuid,
            'seen' => $setup->key(),
            'first' => $this->first($request, $server, $setup, $offered, $setup->types()),
            'software' => array_map(fn (array $one): string => $one['label'], Setup::SOFTWARE),
        ]);
    }

    public function games(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');

        return new JsonResponse(['games' => Sources::on('modrinth') ? Modrinth::games() : []]);
    }

    /** Every world folder of the server; the first one is the world it plays. */
    public function worlds(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');
        $node = new Node($server);
        $setup = Setup::of($server, $node);
        $all = [];
        foreach ($setup->about()['game'] === 'minecraft' ? array_filter($node->folder(''), fn (array $one): bool => $one['folder']) : [] as $name => $_) {
            $name = (string) $name;
            // Copies Market and Versions have put aside are not worlds to work on.
            if ($name !== $setup->world && preg_match('/^\.|^(plugins|mods|libraries|versions|config|logs|cache|crash-reports)$|_(before|after)_\d+$/', $name) !== 1 && count($all) < 20 && isset($node->folder($name)['level.dat'])) {
                $all[] = $name;
            }
        }

        return new JsonResponse(['worlds' => [$setup->world, ...$all]]);
    }

    public function choose(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'install');
        $want = $request->validate(['software' => ['present', 'nullable', 'string', Rule::in(array_keys(Setup::SOFTWARE))], 'game' => ['present', 'nullable', 'string', 'regex:/^\d{1,2}\.\d{1,2}(\.\d{1,2})?$/D']]);
        Setup::choose($server, $want['software'], $want['game']);
        Activity::event('market:setup')->subject($server)->property(['software' => Setup::SOFTWARE[$want['software']]['label'] ?? '-', 'game' => $want['game'] ?? '-'])->log();

        return new JsonResponse(['setup' => Setup::of($server)->toArray()]);
    }

    public function filters(Request $request, Server $server): JsonResponse
    {
        [$setup, $source, $type] = $this->from($request, $server);

        return new JsonResponse(Ask::gently(fn (): array => $source->filters($setup, $type)));
    }

    public function search(Request $request, Server $server): JsonResponse
    {
        [$setup, $source, $type] = $this->from($request, $server);

        return new JsonResponse(Ask::gently(fn (): array => $this->found($server, $setup, $source, $type, $request->validate(self::WANTED))));
    }

    /**
     * What the page shows first, in the same answer as the page itself: the list for what stands in the address, as far as we know it without asking anybody.
     * Whatever is missing or not allowed here is left out, and the page asks for it by itself and hears why.
     *
     * @param  list<array{id: string, types: list<string>, sorts: list<string>}>  $offered
     * @param  list<string>  $types
     * @return array{ask: array<string, mixed>, filters: array<string, mixed>|null, found: array<string, mixed>|null}|null
     */
    private function first(Request $request, Server $server, Setup $setup, array $offered, array $types): ?array
    {
        $said = Validator::make($request->query(), self::WANTED + ['type' => ['nullable', 'string'], 'source' => ['nullable', 'string'], 'all' => ['nullable', 'boolean']]);
        if ($request->hasAny(['tab', 'project']) || $said->fails()) {
            return null;
        }
        $want = $said->validated();
        // The same choice as in src/Browse.tsx, choice(): what is asked for if it is there, or else what comes first.
        $types = array_values(array_filter($types, fn (string $type): bool => array_any($offered, fn (array $one): bool => in_array($type, $one['types'], true))));
        $type = in_array($want['type'] ?? '', $types, true) ? $want['type'] : (array_find($types, $setup->can(...)) ?? $types[0] ?? null);
        $from = array_values(array_filter($offered, fn (array $one): bool => in_array($type, $one['types'], true)));
        $one = array_find($from, fn (array $one): bool => $one['id'] === ($want['source'] ?? '')) ?? $from[0] ?? null;
        if ($type === null || $one === null) {
            return null;
        }
        $ask = ['source' => $one['id'], 'type' => $type, 'q' => $want['q'] ?? '', 'sort' => in_array($want['sort'] ?? '', $one['sorts'], true) ? $want['sort'] : $one['sorts'][0], 'tag' => $want['tag'] ?? '', 'game' => ($wide = $type === 'modpack' || (($want['all'] ?? false) && in_array($one['id'], ['modrinth', 'curseforge'], true))) ? $want['game'] ?? '' : '', 'loader' => $wide && in_array($type, ['modpack', 'mod'], true) ? $want['loader'] ?? '' : '', 'fitting' => $type === 'modpack' || ($want['all'] ?? false) ? 0 : 1, 'both' => ($want['both'] ?? false) && $type === 'mod' ? 1 : 0, 'page' => (int) ($want['page'] ?? 1)];
        $known = function (callable $say): ?array {
            try {
                return Ask::gently($say, now: true);
            } catch (Trouble) {
                return null;
            }
        };

        return ['ask' => $ask, 'filters' => $known(fn (): array => Sources::get($one['id'])->filters($setup, $type)), 'found' => $known(fn (): array => $this->found($server, $setup, Sources::get($one['id']), $type, $ask))];
    }

    /** @param array<string, mixed> $want @return array<string, mixed> */
    private function found(Server $server, Setup $setup, Source $source, string $type, array $want): array
    {
        $found = $source->search($setup, $type, ['q' => trim($want['q'] ?? ''), 'sort' => $want['sort'] ?? 'relevance', 'tag' => $want['tag'] ?? '', 'game' => $want['game'] ?? '', 'loader' => $want['loader'] ?? '', 'fitting' => $type !== 'modpack' && ($want['fitting'] ?? true), 'both' => (bool) ($want['both'] ?? false), 'page' => (int) ($want['page'] ?? 1)]);
        $here = $this->installed($server, $setup);

        return [
            'hits' => array_values(array_map(fn (array $one): array => [...array_diff_key($one, ['games' => 1]), 'icon' => Page::picture($one['icon']), 'link' => Page::link($one['link']), 'here' => $here[$one['source'].':'.$one['id']] ?? null, 'range' => self::range($one['games'])], array_filter($found['hits'], fn (array $one): bool => ! Sources::blocked($one)))),
            'total' => $found['total'], 'pages' => min(500, $found['pages']),
        ];
    }

    public function project(Request $request, Server $server): JsonResponse
    {
        [$setup, $source] = $this->from($request, $server);
        $one = Ask::gently(fn (): array => $source->project($this->id($request)));
        abort_if(Sources::blocked($one), 404);

        return new JsonResponse([
            ...$one, 'icon' => Page::picture($one['icon']), 'link' => Page::link($one['link']), 'body' => Page::tree($one['body']), 'range' => self::range($one['games']),
            'licence' => ['name' => $one['licence']['name'], 'link' => Page::open($one['licence']['link'])], 'links' => array_filter(array_map(Page::open(...), $one['links'])),
            'gallery' => array_map(fn (array $shot): array => ['src' => Page::picture($shot['url'], 'wide'), 'title' => $shot['title']], $one['gallery']),
            'here' => $this->installed($server, $setup)[$one['source'].':'.$one['id']] ?? null,
        ]);
    }

    public function versions(Request $request, Server $server): JsonResponse
    {
        [$setup, $source, $type] = $this->from($request, $server);
        $all = $source->versions($this->id($request), $setup, $type, $request->boolean('fitting', true));

        return new JsonResponse(['more' => count($all) > 100, 'versions' => array_map(fn (array $one): array => $this->brief($one, $setup, $type), array_slice($all, 0, 100))]);
    }

    public function version(Request $request, Server $server): JsonResponse
    {
        [$setup, $source, $type] = $this->from($request, $server);
        $one = $source->version($this->id($request), $this->id($request, 'version'), $setup, $type);

        return new JsonResponse($this->brief($one, $setup, $type) + ['changes' => Page::tree($one['changes']), 'needs' => array_map(fn (array $need): array => $need + ['name' => $this->called($need)], array_slice(array_values(array_filter($one['needs'], fn (array $need): bool => $need['kind'] !== 'inside')), 0, 20))]);
    }

    /** Which projects are in one version of a pack. CurseForge says it only once a pack is read. */
    public function inside(Request $request, Server $server): JsonResponse
    {
        [$setup, $source, $type] = $this->from($request, $server);
        if (! $source instanceof Modrinth || $type !== 'modpack') {
            return new JsonResponse(['inside' => null]);
        }
        $needs = array_filter($source->version($this->id($request), $this->id($request, 'version'), $setup, $type)['needs'], fn (array $need): bool => $need['kind'] === 'inside');
        $found = $source->projects(array_slice(array_values(array_unique(array_filter(array_column($needs, 'id')))), 0, 1000));
        usort($found, fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));
        $said = array_map(fn (array $one): array => ['title' => $one['title'], 'icon' => Page::picture($one['icon']), 'link' => Page::link($one['link'])], $found);

        // Files that belong to no project have only a name.
        return new JsonResponse(['inside' => $said, 'more' => array_values(array_filter(array_map(fn (array $need): string => $need['id'] === null ? $need['title'] : '', $needs)))]);
    }

    public function changes(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');
        $all = Change::query()->with('user')->where('server_id', $server->id)->latest('id')->limit(50)->get();

        return new JsonResponse(['changes' => $all->map(fn (Change $change): array => self::show($change, $server, $request))]);
    }

    public function change(Request $request, Server $server, string $change): JsonResponse
    {
        Guard::let($request, $server, 'view');

        return new JsonResponse(self::show(self::find($server, $change), $server, $request));
    }

    public static function find(Server $server, string $uuid): Change
    {
        return Change::query()->where('server_id', $server->id)->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    public static function show(Change $change, Server $server, Request $request): array
    {
        $about = $change->toShow();
        $about['may'] = Guard::can($request, $server, Guard::forKind($change->kind));

        return $about;
    }

    /** @return array{Setup, Sources\Source, string} */
    private function from(Request $request, Server $server): array
    {
        Guard::let($request, $server, 'view');
        $want = $request->validate(['source' => ['required', 'string', Rule::in(array_keys(Sources::ALL))], 'type' => ['required', 'string', 'in:plugin,mod,modpack,datapack,resourcepack']]);
        $source = Sources::get($want['source']);
        Limits::check($server, $want['source'], $want['type']);
        $setup = Setup::of($server);
        if (! in_array($want['type'], $source->types($setup), true)) {
            throw new Trouble('kind');
        }

        return [$setup, $source, $want['type']];
    }

    private function id(Request $request, string $name = 'id'): string
    {
        return $request->validate([$name => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][\w.+ -]*$/D']])[$name];
    }

    /** What we know to be installed, from the last look at the folders. @return array<string, string> version by source:project */
    private function installed(Server $server, Setup $setup): array
    {
        $places = (new Shelf($server, $setup, new Node($server)))->places();

        return Known::query()->where('server_id', $server->id)->whereNotNull('origin')->get()->filter(fn (Known $row): bool => isset($places[Node::parent($row->path)]))->mapWithKeys(fn (Known $row): array => [$row->origin['source'].':'.$row->origin['project'] => $row->origin['number']])->all();
    }

    private function called(array $need): string
    {
        if ($need['title'] !== '' || $need['id'] === null) {
            return $need['title'];
        }
        try {
            return Sources::get($need['source'])->project($need['id'])['title'];
        } catch (Trouble) {
            return $need['id'];
        }
    }

    private function brief(array $one, Setup $setup, string $type): array
    {
        return ['id' => $one['id'], 'number' => $one['number'], 'name' => $one['name'], 'date' => $one['date'], 'channel' => $one['channel'], 'loaders' => $one['loaders'], 'range' => self::range($one['games']), 'downloads' => $one['downloads'],
            'size' => $one['file']['size'] ?? null, 'file' => ($one['file']['unpack'] ?? false) ? null : ($one['file']['name'] ?? null), 'away' => Page::open($one['away']), 'fits' => $setup->fits($one, $type)];
    }

    /** "1.20.1, 1.20.2, 1.20.4, 26.4" says less than "1.20.1 to 26.4". Only releases. @param list<string> $games */
    public static function range(array $games): string
    {
        $games = array_values(preg_grep('/^\d+\.\d+(\.\d+)?$/', $games) ?: []);
        usort($games, version_compare(...));

        return match (count($games)) {
            0 => '', 1 => $games[0], default => $games[0].' - '.end($games)
        };
    }
}
