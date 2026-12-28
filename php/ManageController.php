<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Market\Sources\CurseForge;
use Market\Sources\Sources;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Versions\Versions;

/** What is on the server, and everything that changes it. */
final class ManageController
{
    public function installed(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');
        $node = new Node($server);
        $shelf = $this->shelf($server, $node);
        $files = $shelf->all();

        return new JsonResponse([
            'files' => array_map(fn (array $one): array => [...array_diff_key($one, ['sha1' => 1]), 'origin' => $one['origin'] === null ? null : [...$one['origin'], 'icon' => Page::picture($one['origin']['icon']), 'link' => Page::link($one['origin']['link'])]], $files),
            // Only somebody who may change something here sets the reading off; looking changes nothing.
            'tidy' => $this->mayRead($request, $server) && (array_any($files, fn (array $one): bool => ! $one['read']) || $shelf->gone($files) !== []),
            'unread' => count(array_filter($files, fn (array $one): bool => ! $one['read'])),
            'resourcepack' => $this->resourcepack($server, $node),
            'restart' => $this->restart($server, $node),
            // Goes along when it is known, so nobody has to ask a second time.
            'updates' => array_any($files, fn (array $one): bool => ! $one['read']) || ($known = $shelf->updatesKnown()) === null ? null : (object) $known,
            'setup' => Setup::of($server, $node)->key(),
            'pack' => Packed::current($server)?->toShow(),
        ]);
    }

    private function mayRead(Request $request, Server $server): bool
    {
        return array_any(['install', 'manage', 'packs'], fn (string $what): bool => Guard::can($request, $server, $what));
    }

    public function identify(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');
        abort_unless($this->mayRead($request, $server), 403);

        return new JsonResponse(['unread' => $this->shelf($server, new Node($server))->identify()]);
    }

    public function updates(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');

        return new JsonResponse(['updates' => (object) $this->shelf($server, new Node($server))->updates($request->boolean('again') && $this->mayRead($request, $server))]);
    }

    public function plan(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'install');
        $plan = $this->planned($request, $server);

        return new JsonResponse([
            ...$plan,
            'move' => $plan['move'] ?? null,
            'items' => array_map(fn (array $item): array => [...array_intersect_key($item, array_flip(['source', 'project', 'title', 'type', 'for', 'version', 'number', 'does', 'was', 'older', 'there', 'checked', 'path'])), 'icon' => Page::picture($item['icon']), 'link' => Page::link($item['link']), 'size' => $item['file']['size']], $plan['items']),
            'offers' => array_map(fn (array $offer): array => ['icon' => Page::picture($offer['icon'])] + $offer, $plan['offers']),
        ]);
    }

    public function install(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'install');
        $agreed = $request->validate(['key' => ['required', 'string', 'size:64'], 'agreed' => ['array', 'max:40'], 'agreed.*' => ['string', 'max:255'], 'restart' => ['boolean']]);
        Change::free($server);
        $plan = $this->planned($request, $server);
        if (! hash_equals($plan['key'], $agreed['key'])) {
            throw new Trouble('changed', status: 409);
        }
        $steps = Planner::steps($plan, $agreed['agreed'] ?? []);
        if ($steps === []) {
            throw new Trouble('same');
        }
        if (($plan['move'] ?? null) !== null) {
            return $this->installMoving($request, $server, $plan, $steps, (bool) ($agreed['restart'] ?? false));
        }
        $items = array_values(array_filter($plan['items'], fn (array $item): bool => $item['does'] !== 'same'));
        $kind = array_all($items, fn (array $item): bool => $item['does'] === 'update') ? 'update' : 'install';
        $names = array_map(fn (array $item): string => $item['title'].' '.$item['number'], $items);
        $older = $kind === 'update' && array_all($items, fn (array $item): bool => $item['older']);
        $change = $this->begin($request, $server, $kind, ['title' => $this->title(array_column($items, 'title')), 'names' => $names, 'older' => $older], $steps, (bool) ($agreed['restart'] ?? false));
        Activity::event($older ? 'market:older' : "market:$kind")->subject($server)->property(['names' => implode(', ', $names)])->log();

        return $this->said($change, $server, $request);
    }

    public function remove(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'manage');
        $want = $request->validate(['paths' => ['required_without:resourcepack', 'array', 'min:1', 'max:100'], 'paths.*' => ['string', 'max:1000', 'distinct'], 'settings' => ['boolean'], 'resourcepack' => ['boolean'], 'restart' => ['boolean']]);
        if ($want['resourcepack'] ?? false) {
            $steps = [['act' => 'lines', 'path' => 'server.properties', 'data' => ['set' => ['resource-pack' => '', 'resource-pack-sha1' => '', 'resource-pack-id' => null]]]];
            $names = [$this->resourcepack($server, new Node($server))['title'] ?? throw new Trouble('missing', ['name' => 'resource-pack'])];
        } else {
            $files = $this->pick($server, $want['paths']);
            $paths = array_column($files, 'path');
            if ($want['settings'] ?? false) {
                array_push($paths, ...array_values(array_unique(array_filter(array_column($files, 'settings')))));
            }
            $steps = array_map(fn (string $path): array => ['act' => 'aside', 'path' => $path, 'data' => []], $paths);
            $names = array_map($this->name(...), $files);
        }
        $change = $this->begin($request, $server, 'remove', ['title' => $this->title($names), 'names' => $names], $steps, (bool) ($want['restart'] ?? false));
        Activity::event('market:remove')->subject($server)->property(['names' => implode(', ', $names)])->log();

        return $this->said($change, $server, $request);
    }

    /** Off means: another ending, so the server does not load it and everything stays where it is. */
    public function switch(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'manage');
        $want = $request->validate(['path' => ['required_without:paths', 'string', 'max:1000'], 'paths' => ['array', 'list', 'min:1', 'max:100'], 'paths.*' => ['string', 'max:1000', 'distinct'], 'on' => ['required', 'boolean'], 'restart' => ['boolean']]);
        $on = (bool) $want['on'];
        $node = new Node($server);
        // Of several, those that are so already are left as they are.
        $files = array_values(array_filter($this->pick($server, $want['paths'] ?? [$want['path']], $node), fn (array $file): bool => $file['off'] === $on && ! $file['folder']));
        if ($files === []) {
            throw new Trouble('same');
        }
        $steps = [];
        foreach ($files as $file) {
            $to = $on ? substr($file['path'], 0, -strlen(Shelf::OFF)) : $file['path'].Shelf::OFF;
            if ($node->stat($to) !== null) {
                throw new Trouble('there', ['name' => basename($to)], 409);
            }
            $steps[] = ['act' => 'rename', 'path' => $file['path'], 'data' => ['to' => $to]];
        }
        $names = array_map($this->name(...), $files);
        $change = $this->begin($request, $server, 'switch', ['title' => $this->title($names), 'names' => $names, 'on' => $on], $steps, (bool) ($want['restart'] ?? false));
        Activity::event($on ? 'market:on' : 'market:off')->subject($server)->property(['names' => implode(', ', $names)])->log();

        return $this->said($change, $server, $request);
    }

    /** Mods for software this server does not have: Versions changes that first, all of it in one change that goes back as a whole. */
    private function installMoving(Request $request, Server $server, array $plan, array $puts, bool $start): JsonResponse
    {
        Guard::let($request, $server, 'packs');
        $move = $plan['move'];
        if ($move['how'] !== null) {
            throw new Trouble($move['how'], ['software' => $move['to']['name']], 409);
        }
        if ($move['stops'] !== []) {
            throw new Trouble('stopped', ['reason' => $move['stops'][0]['text']], 409);
        }
        abort_if($move['rights'] !== [] || ($start && ! $request->user()->can('control.start', $server)), 403);
        $names = array_map(fn (array $item): string => $item['title'].' '.$item['number'], $plan['items']);
        $change = Change::begin($server, $request->user(), 'install', ['title' => $this->title(array_column($plan['items'], 'title')), 'names' => [trim($move['to']['name'].' '.$move['to']['version']), ...$names], 'whole' => true, 'was_running' => $move['running'], 'guard' => $start],
            fn (Change $change): array => [
                ['act' => 'stop', 'path' => '', 'data' => []],
                ...array_map(fn (string $folder): array => ['act' => 'rename', 'path' => $folder, 'data' => ['to' => "{$folder}_before_{$change->id}", 'folder' => true]], $move['folders']),
                ['act' => 'software', 'path' => '', 'data' => ['want' => $plan['want'] + ['world' => $move['wish'] ?? 'along']]],
                ...$puts,
                ...($start ? [['act' => 'start', 'path' => '', 'data' => []]] : []),
            ]);
        Activity::event('market:install')->subject($server)->property(['names' => implode(', ', $names)])->log();

        return $this->said($change, $server, $request);
    }

    /**
     * @param  array<string, mixed>  $about
     * @param  list<array{act: string, path: string, data: array<string, mixed>}>  $steps
     * @param  bool  $restart  start the server with it at once, and take everything back when it does not come up
     */
    private function begin(Request $request, Server $server, string $kind, array $about, array $steps, bool $restart): Change
    {
        if ($restart) {
            $running = (new Node($server))->state()['running'];
            abort_unless($request->user()->can('control.start', $server) && (! $running || $request->user()->can('control.stop', $server)), 403);
            // The files come while it still runs, so it is off for as short as possible.
            $steps = [...$steps, ...($running ? [['act' => 'stop', 'path' => '', 'data' => []]] : []), ['act' => 'start', 'path' => '', 'data' => []]];
            $about += ['guard' => true, 'whole' => true, 'was_running' => $running];
        }

        return Change::begin($server, $request->user(), $kind, $about, $steps);
    }

    /** Stops a change that is under way: what it did so far is taken back. */
    public function cancel(Request $request, Server $server, string $change): JsonResponse
    {
        $change = $this->mine($request, $server, $change);
        if (! $change->stoppable()) {
            throw new Trouble('changed', status: 409);
        }
        // What stopped a server or changes its software needs the same rights on the way back as undo().
        abort_if($change->whole() && ! $request->user()->can('control.stop', $server) && (new Node($server))->state()['running'], 403);
        $change->halt($request->user());
        ChangeJob::dispatch($change->id);

        return $this->said($change, $server, $request);
    }

    public function readPack(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'packs');
        $want = $request->validate(['source' => ['required', 'in:modrinth,curseforge'], 'project' => ['required', 'string', 'regex:/^[\w.-]{1,64}$/D'], 'version' => ['nullable', 'string', 'regex:/^[\w.-]{1,64}$/D']]);
        Change::free($server);
        $setup = Setup::of($server);
        $from = Sources::get($want['source']);
        Limits::check($server, $want['source'], 'modpack');
        if (! in_array('modpack', $from->types($setup), true)) {
            throw new Trouble('kind');
        }
        $about = $from->project($want['project']);
        if (Sources::blocked($about)) {
            throw new Trouble('blocked', ['name' => $about['title']], 403);
        }
        $version = ($want['version'] ?? null) === null
            ? (Shelf::best($from->versions($about['id'], $setup, 'modpack', false)) ?? throw new Trouble('gone', ['name' => Sources::ALL[$want['source']][0]]))
            : $from->version($about['id'], $want['version'], $setup, 'modpack');
        if ($version['away'] !== null) {
            throw new Trouble('pack_away', ['name' => $about['title']]);
        }
        if (($version['file'] ?? null) === null || ! str_ends_with($version['file']['name'], $want['source'] === 'modrinth' ? '.mrpack' : '.zip')) {
            throw new Trouble('pack');
        }
        if ($version['file']['size'] > Shelf::limit() * 5) {
            throw new Trouble('large', ['name' => $version['file']['name']]);
        }
        $side = $from instanceof CurseForge ? $from->side($about['id'], $version['id']) : null;
        // One that is too large, or without a checksum, is left; the pack for players says the same things.
        $side = $side === null || $side['sums'] === [] || $side['size'] > Shelf::limit() * 5 ? null : ['url' => $side['url'], 'sums' => $side['sums']];
        // One pack is looked at at a time; one that was read and never agreed to makes room.
        Change::query()->where('server_id', $server->id)->where('status', 'review')->get()->each(fn (Change $old) => $this->drop($old));
        $change = Change::begin($server, $request->user(), 'pack', [
            'title' => $about['title'], 'names' => [$about['title'].' '.$version['number']], 'icon' => Page::picture($about['icon']), 'picture' => $about['icon'], 'source' => $want['source'], 'project' => $about['id'], 'version' => $version['id'], 'number' => $version['number'],
            'pack' => ['url' => $version['file']['url'], 'sums' => $version['file']['sums']],
        ] + ($side === null ? [] : ['side' => $side]), [], 'reading');

        return $this->said($change, $server, $request);
    }

    /** What a pack that was read asks of the server itself. Asked while the summary is open, so it is never an old answer. */
    public function planPack(Request $request, Server $server, string $change): JsonResponse
    {
        Guard::let($request, $server, 'packs');
        $want = $request->validate(['world' => ['nullable', 'in:along,fresh']]);

        return new JsonResponse($this->move($request, $server, new Node($server))->plan($this->reviewed($server, $change)->about['review'], $want['world'] ?? null));
    }

    public function startPack(Request $request, Server $server, string $change): JsonResponse
    {
        Guard::let($request, $server, 'packs');
        $want = $request->validate(['aside' => ['required', 'boolean'], 'backup' => ['required', 'boolean'], 'start' => ['boolean'], 'theirs' => ['boolean'], 'world' => ['nullable', 'in:along,fresh'], 'unfit' => ['boolean'], 'tight' => ['boolean'], 'guard' => ['boolean'], 'clean' => ['boolean'], 'keep' => ['array', 'max:300'], 'keep.*' => ['string', 'size:40']]);
        $change = $this->reviewed($server, $change);
        $review = $change->about['review'];
        // Asked again here: a pack may have been read before the plan changed.
        Limits::check($server, $change->about['source'] ?? 'modrinth', 'modpack');
        Limits::size($server, (int) ($review['largest'] ?? 0), (string) $change->about['title']);
        $node = new Node($server);
        $move = $this->move($request, $server, $node);
        $plan = $move->plan($review, $want['world'] ?? null);
        $unfit = $plan['how'] !== null;
        if ($unfit && ! ($want['unfit'] ?? false)) {
            throw new Trouble($plan['how'], ['software' => $plan['to']['name']], 409);
        }
        if ($plan['stops'] !== []) {
            throw new Trouble('stopped', ['reason' => $plan['stops'][0]['text']], 409);
        }
        abort_if($plan['rights'] !== [], 403);
        if ($plan['memory']['tight'] && ! ($want['tight'] ?? false)) {
            throw new Trouble('tight', ['has' => $plan['memory']['has'], 'wants' => $plan['memory']['wants']], 409);
        }
        // An old world and an older game: the person has to have seen that a new one begins.
        if ($plan['older'] && ($want['world'] ?? null) !== 'fresh') {
            throw new Trouble('older', status: 409);
        }
        abort_if($want['backup'] && ! $request->user()->can('backup.create', $server), 403);
        if ($want['backup'] && $plan['no_backup'] !== null) {
            throw new Trouble('backups', status: 409);
        }
        // Files somebody has to fetch by hand are missing: a start could only fail.
        $start = ($want['start'] ?? false) && ($review['byhand'] ?? []) === [] && ! $unfit;
        abort_if($start && ! $request->user()->can('control.start', $server), 403);
        Change::free($server);
        $wants = $unfit || ! $plan['change'] ? null : $move->wants($review['loader'], $review['game'], $review['loader_version']);
        // Mods only players need that the person wants on the server all the same.
        $review = ['players' => array_values(array_diff($review['players'] ?? [], $want['keep'] ?? []))] + $review;
        $change->update(['about' => ['was_running' => $plan['running'], 'review' => $review, 'guard' => $start && ($want['guard'] ?? false), 'agreed' => [
            'aside' => (bool) $want['aside'], 'backup' => (bool) $want['backup'], 'start' => $start, 'theirs' => (bool) ($want['theirs'] ?? false), 'running' => $plan['running'],
            'want' => $wants === null ? null : $wants + ['world' => $plan['wish'] ?? 'along'], 'folders' => array_values(array_unique([...($wants === null ? [] : $plan['folders']), ...(($want['clean'] ?? false) ? $move->settings() : [])])),
        ]] + $change->about]);
        $change->turn('waiting', ['review']);
        Activity::event('market:pack')->subject($server)->property(['names' => $change->about['names'][0]])->log();

        return $this->said($change, $server, $request);
    }

    /** What taking the pack off would mean. */
    public function planOut(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'packs');

        return new JsonResponse(array_diff_key((new Out($server, $request->user(), new Node($server)))->plan(), ['steps' => 1]) + ['no_backup' => Move::noBackup($server)]);
    }

    public function out(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'packs');
        $want = $request->validate(['software' => ['required', 'boolean'], 'backup' => ['required', 'boolean'], 'start' => ['boolean']]);
        $user = $request->user();
        abort_if($want['backup'] && ! $user->can('backup.create', $server), 403);
        if ($want['backup'] && Move::noBackup($server) !== null) {
            throw new Trouble('backups', status: 409);
        }
        abort_if(($want['start'] ?? false) && ! $user->can('control.start', $server), 403);
        $plan = (new Out($server, $user, new Node($server)))->plan($want['software'], $want['backup'], $want['start'] ?? false);
        if ($want['software'] && $plan['software'] !== null && $plan['software']['stops'] !== []) {
            throw new Trouble('stopped', ['reason' => $plan['software']['stops'][0]['text']], 409);
        }
        abort_if($plan['rights'] !== [], 403);
        $change = Change::begin($server, $user, 'unpack', ['title' => $plan['title'], 'names' => [$plan['title'].' '.$plan['number']], 'pack_id' => $plan['id'], 'was_running' => $plan['running']], $plan['steps']);
        Activity::event('market:unpack')->subject($server)->property(['names' => $plan['title'].' '.$plan['number']])->log();

        return $this->said($change, $server, $request);
    }

    /** What was put aside whole, and how much of the disk it takes. */
    public function kept(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');

        return new JsonResponse(['kept' => $this->aside($server)->all(), 'may' => Guard::can($request, $server, 'packs')]);
    }

    public function deleteKept(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'packs');
        $name = $request->validate(['name' => ['required', 'string', 'max:200']])['name'];
        $this->aside($server)->delete($name);
        Activity::event('market:kept')->subject($server)->property(['names' => $name])->log();

        return new JsonResponse(null, 204);
    }

    private function aside(Server $server): Kept
    {
        $node = new Node($server);

        return new Kept($server, $node, Setup::of($server, $node)->world);
    }

    private function reviewed(Server $server, string $change): Change
    {
        $change = BrowseController::find($server, $change);

        return $change->status === 'review' && ! $change->outdated() ? $change : throw new Trouble('changed', status: 409);
    }

    private function move(Request $request, Server $server, Node $node): Move
    {
        return new Move($server, $request->user(), Setup::of($server, $node), $node);
    }

    public function dropPack(Request $request, Server $server, string $change): JsonResponse
    {
        $change = $this->mine($request, $server, $change);
        if ($change->status !== 'review') {
            throw new Trouble('changed', status: 409);
        }
        $this->drop($change);

        return new JsonResponse(null, 204);
    }

    public function undo(Request $request, Server $server, string $change): JsonResponse
    {
        $change = $this->mine($request, $server, $change);
        if (! $change->undoable()) {
            throw new Trouble('later', ['name' => (string) ($change->follower()?->about['title'] ?? '')], 409);
        }
        if ($change->whole()) {
            abort_if((new Node($server))->state()['running'] && ! $request->user()->can('control.stop', $server), 403);
            // The port of crossplay goes or comes back with it, and that is a right of the panel.
            foreach ($change->steps()->where('act', 'port')->get() as $step) {
                $leaves = ! ($step->data['off'] ?? false);
                abort_if((! $leaves || ($step->data['own'] ?? false)) && ! $request->user()->can($leaves ? 'allocation.delete' : 'allocation.create', $server), 403);
            }
            // Said now, not after the files are back and the software is not.
            $software = $change->steps()->where('act', 'software')->first()?->data['id'] ?? null;
            if ($software !== null && Versioned::there() === 'yes') {
                $may = Versions::undoable($server, $software) ? Versions::planBack($server, $request->user(), $software, Move::BY)['rights'] === [] : $request->user()->can('ext.versions.change', $server);
                throw_unless($may, new Trouble('software_rights', status: 403));
            }
        }
        // The way back is taken with the rights of whoever asks for it.
        $change->update(['about' => ['back_by' => $request->user()->id] + $change->about]);
        $change->turn('undoing', ['done', 'failed']);
        Activity::event('market:undo')->subject($server)->property(['names' => implode(', ', array_slice($change->about['names'] ?? [], 0, 10))])->log();

        return $this->said($change, $server, $request);
    }

    public function goOn(Request $request, Server $server, string $change): JsonResponse
    {
        $change = $this->mine($request, $server, $change);
        $this->left($request, $server, $change);
        $change->turn($change->steps()->exists() || isset($change->about['agreed']) ? 'waiting' : 'reading', ['failed']);

        return $this->said($change, $server, $request);
    }

    /** What is left to do is asked for by whoever goes on: with the plan and the rights of the panel it needed at the beginning. */
    private function left(Request $request, Server $server, Change $change): void
    {
        $kind = ['crossplay' => 'crossplay', 'addons' => 'addon'][$change->kind] ?? null;
        $kind === null || Limits::kind($server, $kind);
        $can = fn (string $right): bool => (bool) $request->user()->can($right, $server);
        $steps = $change->steps()->get();
        $acts = $steps->where('done', false)->pluck('act')->all();
        if ($steps->isEmpty() && isset($change->about['agreed'])) {
            $agreed = $change->about['agreed'];
            $acts = [...(($agreed['start'] ?? false) ? ['stop', 'start'] : []), ...($change->kind === 'pack' || ($agreed['beta'] ?? false) ? ['stop'] : [])];
        }
        abort_if(in_array('start', $acts, true) && ! $can('control.start'), 403);
        abort_if(array_intersect(['stop', 'level', 'software'], $acts) !== [] && ! $can('control.stop') && (new Node($server))->state()['running'], 403);
        foreach ($steps->where('done', false)->where('act', 'port') as $step) {
            $leaves = $step->data['off'] ?? false;
            abort_if(($leaves || ($step->data['id'] === null && ! isset($step->data['port']))) && ! $can($leaves ? 'allocation.delete' : 'allocation.create'), 403);
        }
    }

    private function mine(Request $request, Server $server, string $uuid): Change
    {
        Guard::let($request, $server, 'view');
        $change = BrowseController::find($server, $uuid);
        Guard::let($request, $server, Guard::forKind($change->kind));

        return $change;
    }

    private function drop(Change $change): void
    {
        @unlink($change->pack());
        @unlink($change->side());
        $change->dropSent();
        $change->delete();
    }

    /** @return array<string, mixed> */
    private function planned(Request $request, Server $server): array
    {
        $want = $request->validate([
            'items' => ['required', 'array', 'list', 'min:1', 'max:30'], 'items.*.source' => ['required', 'string', Rule::in(array_keys(Sources::ALL))], 'items.*.project' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][\w.-]*$/D'],
            'items.*.version' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9][\w.+ -]*$/D'], 'items.*.type' => ['required', 'string', 'in:plugin,mod,datapack,resourcepack'], 'items.*.again' => ['boolean'],
            'world' => ['nullable', 'string', 'max:200'], 'keep' => ['array', 'max:30'], 'keep.*' => ['string', 'max:130'], 'to' => ['nullable', 'in:fabric,quilt,forge,neoforge'],
        ]);
        $node = new Node($server);
        $setup = Setup::of($server, $node);
        if (($want['world'] ?? null) !== null && $want['world'] !== $setup->world) {
            throw_unless(Names::isPath($want['world']) && ! str_contains($want['world'], '/') && $node->stat("{$want['world']}/level.dat") !== null, new Trouble('missing', ['name' => mb_substr($want['world'], 0, 60)], 404));
            $setup = $setup->in($want['world']);
        }

        $to = $want['to'] ?? null;
        if ($to === null) {
            return (new Planner($server, $setup, $node, new Shelf($server, $setup, $node)))->plan($want['items'], $want['keep'] ?? []);
        }
        // Other software for a mod: worked out for the server as it will be then.
        Guard::let($request, $server, 'packs');
        if ($setup->can('mod') || $setup->game === null || array_any($want['items'], fn (array $one): bool => $one['type'] !== 'mod')) {
            throw new Trouble('kind');
        }
        $then = $setup->toward($to, $setup->game);
        $plan = (new Planner($server, $then, $node, new Shelf($server, $then, $node)))->plan($want['items'], $want['keep'] ?? []);
        $move = new Move($server, $request->user(), $setup, $node);

        return ['want' => $move->wants($to, $setup->game, ''), 'move' => $move->plan(['loader' => $to, 'game' => $setup->game, 'loader_version' => '', 'mods' => count($plan['items']), 'size' => $plan['size']], null)] + $plan;
    }

    private function shelf(Server $server, Node $node): Shelf
    {
        return new Shelf($server, Setup::of($server, $node), $node);
    }

    /** Only what Market lists can be named, so a path never leads anywhere else. @param list<string> $paths @return non-empty-list<array<string, mixed>> */
    private function pick(Server $server, array $paths, ?Node $node = null): array
    {
        $all = array_column($this->shelf($server, $node ?? new Node($server))->all(), null, 'path');

        return array_map(fn (string $path): array => $all[$path] ?? throw new Trouble('missing', ['name' => mb_substr(basename($path), 0, 100)], 404), $paths);
    }

    private function name(array $file): string
    {
        return $file['origin']['title'] ?? (($file['about']['name'] ?? '') ?: $file['name']);
    }

    /** @param list<string> $names */
    private function title(array $names): string
    {
        return $names[0].(count($names) > 1 ? ' +'.(count($names) - 1) : '');
    }

    /** @return array{title: string, url: string}|null */
    private function resourcepack(Server $server, Node $node): ?array
    {
        if (! Setup::of($server, $node)->can('resourcepack')) {
            return null;
        }
        $url = Properties::read($node->text('server.properties') ?? '')['resource-pack'] ?? '';
        if ($url === '') {
            return null;
        }
        $step = Step::query()->join('market_changes', 'market_changes.id', '=', 'change_id')->where('server_id', $server->id)->where('act', 'lines')->latest('market_steps.id')->select('market_steps.*')->get()->first(fn (Step $step): bool => ($step->data['set']['resource-pack'] ?? '') === $url);

        return ['title' => $step?->data['title'] ?? rawurldecode(basename((string) parse_url($url, PHP_URL_PATH))), 'url' => (string) Page::link($url)];
    }

    /** Has something changed since the server was started? Plugins and mods are only read at the start. */
    private function restart(Server $server, Node $node): bool
    {
        $last = Change::query()->where('server_id', $server->id)->whereIn('status', ['done', 'undone', 'failed'])->latest('updated_at')->first();
        if ($last === null) {
            return false;
        }
        try {
            $state = $node->state();
        } catch (Trouble) {
            return false;
        }

        return self::waits($last, $state);
    }

    /** A change that starts the server itself has put everything there before. @param array{running: bool, uptime: int} $state */
    public static function waits(Change $last, array $state): bool
    {
        return $state['running'] && ($last->about['started'] ?? $last->updated_at->getTimestamp()) > time() - $state['uptime'];
    }

    private function said(Change $change, Server $server, Request $request): JsonResponse
    {
        return new JsonResponse(BrowseController::show($change->refresh(), $server, $request), 202);
    }
}
