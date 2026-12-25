<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Market\Sources\Sources;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Exceptions\Service\Backup\TooManyBackupsException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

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
            'items' => array_map(fn (array $item): array => [...array_intersect_key($item, array_flip(['source', 'project', 'title', 'type', 'for', 'version', 'number', 'does', 'was', 'older', 'there', 'checked', 'path'])), 'icon' => Page::picture($item['icon']), 'link' => Page::link($item['link']), 'size' => $item['file']['size']], $plan['items']),
            'offers' => array_map(fn (array $offer): array => ['icon' => Page::picture($offer['icon'])] + $offer, $plan['offers']),
        ]);
    }

    public function install(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'install');
        $agreed = $request->validate(['key' => ['required', 'string', 'size:64'], 'agreed' => ['array', 'max:40'], 'agreed.*' => ['string', 'max:255']]);
        Change::free($server);
        $plan = $this->planned($request, $server);
        if (! hash_equals($plan['key'], $agreed['key'])) {
            throw new Trouble('changed', status: 409);
        }
        $steps = Planner::steps($plan, $agreed['agreed'] ?? []);
        if ($steps === []) {
            throw new Trouble('same');
        }
        $items = array_values(array_filter($plan['items'], fn (array $item): bool => $item['does'] !== 'same'));
        $kind = array_all($items, fn (array $item): bool => $item['does'] === 'update') ? 'update' : 'install';
        $names = array_map(fn (array $item): string => $item['title'].' '.$item['number'], $items);
        $older = $kind === 'update' && array_all($items, fn (array $item): bool => $item['older']);
        $change = Change::begin($server, $request->user(), $kind, ['title' => $this->title(array_column($items, 'title')), 'names' => $names, 'older' => $older], $steps);
        Activity::event($older ? 'market:older' : "market:$kind")->subject($server)->property(['names' => implode(', ', $names)])->log();

        return $this->said($change, $server, $request);
    }

    public function remove(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'manage');
        $want = $request->validate(['paths' => ['required_without:resourcepack', 'array', 'min:1', 'max:100'], 'paths.*' => ['string', 'max:1000', 'distinct'], 'resourcepack' => ['boolean']]);
        if ($want['resourcepack'] ?? false) {
            $steps = [['act' => 'lines', 'path' => 'server.properties', 'data' => ['set' => ['resource-pack' => '', 'resource-pack-sha1' => '', 'resource-pack-id' => null]]]];
            $names = [$this->resourcepack($server, new Node($server))['title'] ?? throw new Trouble('missing', ['name' => 'resource-pack'])];
        } else {
            $files = $this->pick($server, $want['paths']);
            $steps = array_map(fn (array $one): array => ['act' => 'aside', 'path' => $one['path'], 'data' => []], $files);
            $names = array_map($this->name(...), $files);
        }
        $change = Change::begin($server, $request->user(), 'remove', ['title' => $this->title($names), 'names' => $names], $steps);
        Activity::event('market:remove')->subject($server)->property(['names' => implode(', ', $names)])->log();

        return $this->said($change, $server, $request);
    }

    /** Off means: another ending, so the server does not load it and everything stays where it is. */
    public function switch(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'manage');
        $want = $request->validate(['path' => ['required', 'string', 'max:1000'], 'on' => ['required', 'boolean']]);
        $on = (bool) $want['on'];
        $node = new Node($server);
        $file = $this->pick($server, [$want['path']], $node)[0];
        if ($file['off'] !== $on || $file['folder']) {
            throw new Trouble('same');
        }
        $to = $on ? substr($file['path'], 0, -strlen(Shelf::OFF)) : $file['path'].Shelf::OFF;
        if ($node->stat($to) !== null) {
            throw new Trouble('there', ['name' => basename($to)], 409);
        }
        $name = $this->name($file);
        $change = Change::begin($server, $request->user(), 'switch', ['title' => $name, 'names' => [$name], 'on' => $on], [['act' => 'rename', 'path' => $file['path'], 'data' => ['to' => $to]]]);
        Activity::event($on ? 'market:on' : 'market:off')->subject($server)->property(['names' => $name])->log();

        return $this->said($change, $server, $request);
    }

    public function readPack(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'packs');
        $want = $request->validate(['source' => ['required', 'in:modrinth'], 'project' => ['required', 'string', 'regex:/^[\w.-]{1,64}$/D'], 'version' => ['nullable', 'string', 'regex:/^[\w.-]{1,64}$/D']]);
        Change::free($server);
        $setup = Setup::of($server);
        $from = Sources::get('modrinth');
        Limits::check($server, 'modrinth', 'modpack');
        if (! in_array('modpack', $from->types($setup), true)) {
            throw new Trouble('kind');
        }
        $about = $from->project($want['project']);
        if (Sources::blocked($about)) {
            throw new Trouble('blocked', ['name' => $about['title']], 403);
        }
        $version = ($want['version'] ?? null) === null
            ? (Shelf::best($from->versions($about['id'], $setup, 'modpack', true)) ?? Shelf::best($from->versions($about['id'], $setup, 'modpack', false)) ?? throw new Trouble('gone', ['name' => 'Modrinth']))
            : $from->version($about['id'], $want['version'], $setup, 'modpack');
        if (($version['file'] ?? null) === null || $version['file']['size'] > Shelf::limit() * 5 || ! str_ends_with($version['file']['name'], '.mrpack')) {
            throw new Trouble('pack');
        }
        // One pack is looked at at a time; one that was read and never agreed to makes room.
        Change::query()->where('server_id', $server->id)->where('status', 'review')->get()->each(fn (Change $old) => $this->drop($old));
        $change = Change::begin($server, $request->user(), 'pack', [
            'title' => $about['title'], 'names' => [$about['title'].' '.$version['number']], 'icon' => Page::picture($about['icon']), 'project' => $about['id'], 'number' => $version['number'],
            'pack' => ['url' => $version['file']['url'], 'sums' => $version['file']['sums']],
        ], [], 'reading');

        return $this->said($change, $server, $request);
    }

    public function startPack(Request $request, Server $server, string $change, InitiatesBackups $backups): JsonResponse
    {
        Guard::let($request, $server, 'packs');
        $want = $request->validate(['aside' => ['required', 'boolean'], 'backup' => ['required', 'boolean'], 'unfit' => ['boolean']]);
        $change = BrowseController::find($server, $change);
        if ($change->status !== 'review') {
            throw new Trouble('changed', status: 409);
        }
        if (! ($change->about['review']['fits'] ?? false) && ! ($want['unfit'] ?? false)) {
            throw new Trouble('unfit', status: 409);
        }
        // Asked again here: a pack may have been read before the plan changed.
        Limits::check($server, 'modrinth', 'modpack');
        Limits::size($server, (int) ($change->about['review']['largest'] ?? 0), (string) $change->about['title']);
        $node = new Node($server);
        if ($node->state()['running']) {
            throw new Trouble('on', status: 409);
        }
        Change::free($server);
        $made = null;
        if ($want['backup']) {
            abort_unless($request->user()->can('backup.create', $server), 403);
            try {
                $made = $backups->initiate($server, mb_substr("Before {$change->about['title']}", 0, 100))->uuid;
            } catch (TooManyBackupsException|TooManyRequestsHttpException) {
                throw new Trouble('backups');
            }
        }
        $change->update(['about' => ['agreed' => ['aside' => (bool) $want['aside'], 'backup' => $made]] + $change->about]);
        $this->again($change, $server, 'waiting', ['review']);
        Activity::event('market:pack')->subject($server)->property(['names' => $change->about['names'][0]])->log();

        return $this->said($change, $server, $request);
    }

    public function dropPack(Request $request, Server $server, string $change): JsonResponse
    {
        Guard::let($request, $server, 'packs');
        $change = BrowseController::find($server, $change);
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
        if ($change->kind === 'pack' && (new Node($server))->state()['running']) {
            throw new Trouble('on', status: 409);
        }
        $this->again($change, $server, 'undoing', ['done', 'failed']);
        Activity::event('market:undo')->subject($server)->property(['names' => implode(', ', array_slice($change->about['names'] ?? [], 0, 10))])->log();

        return $this->said($change, $server, $request);
    }

    public function goOn(Request $request, Server $server, string $change): JsonResponse
    {
        $change = $this->mine($request, $server, $change);
        $this->again($change, $server, $change->steps()->exists() || isset($change->about['agreed']) ? 'waiting' : 'reading', ['failed']);

        return $this->said($change, $server, $request);
    }

    private function again(Change $change, Server $server, string $status, array $from): void
    {
        Change::free($server, $change->id);
        // Only the first of two clicks finds the change as it was.
        if (Change::query()->whereKey($change->id)->whereIn('status', $from)->update(['status' => $status, 'tries' => 0, 'updated_at' => now()]) !== 1) {
            throw new Trouble('changed', status: 409);
        }
        $change->refresh();
        ChangeJob::dispatch($change->id);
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
        $change->delete();
    }

    /** @return array<string, mixed> */
    private function planned(Request $request, Server $server): array
    {
        $want = $request->validate([
            'items' => ['required', 'array', 'list', 'min:1', 'max:30'], 'items.*.source' => ['required', 'string', Rule::in(array_keys(Sources::ALL))], 'items.*.project' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][\w.-]*$/D'],
            'items.*.version' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9][\w.+ -]*$/D'], 'items.*.type' => ['required', 'string', 'in:plugin,mod,datapack,resourcepack'],
        ]);
        $node = new Node($server);
        $setup = Setup::of($server, $node);

        return (new Planner($server, $setup, $node, new Shelf($server, $setup, $node)))->plan($want['items']);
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
        if (! in_array('resourcepack', Setup::of($server, $node)->types(), true)) {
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

        return $state['running'] && $last->updated_at->getTimestamp() > time() - $state['uptime'];
    }

    private function said(Change $change, Server $server, Request $request): JsonResponse
    {
        return new JsonResponse(BrowseController::show($change->refresh(), $server, $request), 202);
    }
}
