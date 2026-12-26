<?php

declare(strict_types=1);

namespace Market;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Enum\JwtScope;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Nodes\NodeJwt;

/** Behaviour and resource packs of a Bedrock Dedicated Server. */
final class AddonController
{
    public function show(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');
        $node = $this->node($server);
        $user = $request->user();
        $can = fn (string $right): bool => (bool) $user->can($right, $server);

        return new JsonResponse((new Addons($server, $node))->show($request->validate(['world' => ['nullable', 'string', 'max:255']])['world'] ?? null) + [
            'running' => $node->state()['running'], 'most' => intdiv(Limits::bytes($server), 1024 * 1024), 'closed' => ! in_array('addon', Limits::kinds($server), true),
            'can' => ['install' => Guard::can($request, $server, 'install'), 'manage' => Guard::can($request, $server, 'manage'), 'start' => $can('control.start'), 'stop' => $can('control.stop')],
        ]);
    }

    /** An address the browser sends the archive to. It goes straight to the node, as uploads of the panel do. */
    public function upload(Request $request, Server $server, NodeJwt $jwt): JsonResponse
    {
        Guard::let($request, $server, 'install');
        Limits::kind($server, 'addon');
        Busy::check($server);
        $folder = Node::HOME.'/in-'.bin2hex(random_bytes(8));
        $this->node($server)->make($folder);
        Cache::put("market:sent:$server->id:$folder", $request->user()->id, 3600 * 6);
        // So that the daily cleaning knows where to look when nothing comes of it.
        Cache::put(Addons::SENT, array_slice([$folder => [$server->id, time()]] + (array) Cache::get(Addons::SENT, []), 0, 2000, true), 7 * 86400);
        $token = $jwt->issue($server->node, JwtScope::FileUpload, identifiedBy: $request->user()->id.$server->uuid, expiresAt: CarbonImmutable::now()->addMinutes(15), user: $request->user(), claims: ['server_uuid' => $server->uuid])->toString();

        return new JsonResponse(['url' => $server->node->getConnectionAddress().'/upload/file?token='.$token, 'folder' => $folder]);
    }

    /** Reads what was sent. Nothing is changed on the server until somebody has seen what is in it. */
    public function read(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'install');
        Limits::kind($server, 'addon');
        $want = $request->validate(['folder' => ['required', 'string', 'regex:~^\.market/in-[0-9a-f]{16}$~D'], 'file' => ['required', 'string', 'max:240']]);
        $name = Names::file($want['file']);
        if (! preg_match(AddonPack::ENDING, $name)) {
            throw new Trouble('addon_ending', ['name' => $name]);
        }
        Busy::check($server);
        // Redis gives a number back as text.
        throw_if((int) Cache::pull("market:sent:$server->id:{$want['folder']}") !== $request->user()->id, new Trouble('changed', status: 409));
        $there = $this->node($server)->stat("{$want['folder']}/$name");
        throw_if($there === null || $there['folder'], new Trouble('missing', ['name' => $name]));
        Limits::size($server, $there['size'], $name);
        throw_if($there['size'] > Limits::bytes($server), new Trouble('large', ['name' => $name]));
        // One archive is looked at at a time; one that was read and never agreed to makes room.
        Change::query()->where('server_id', $server->id)->where('status', 'review')->get()->each(function (Change $old): void {
            @unlink($old->pack());
            @unlink($old->side());
            $old->dropSent();
            $old->delete();
        });
        $change = Change::begin($server, $request->user(), 'addons', ['title' => $name, 'names' => [$name], 'sent' => ['folder' => $want['folder'], 'name' => $name]], [], 'reading');

        return new JsonResponse(BrowseController::show($change->refresh(), $server, $request), 202);
    }

    public function start(Request $request, Server $server, string $change): JsonResponse
    {
        Guard::let($request, $server, 'install');
        Limits::kind($server, 'addon');
        $want = $request->validate(['packs' => ['required', 'array', 'min:1', 'max:40'], 'packs.*' => ['string', 'regex:/^[0-9a-f]{12}$/D', 'distinct'], 'world' => ['present', 'nullable', 'string', 'max:255'], 'beta' => ['required', 'boolean'], 'start' => ['required', 'boolean']]);
        $change = BrowseController::find($server, $change);
        throw_if($change->kind !== 'addons' || $change->status !== 'review', new Trouble('changed', status: 409));
        Busy::check($server);
        $node = $this->node($server);
        $found = array_filter($change->about['review']['packs'], fn (array $one): bool => in_array($one['key'], $want['packs'], true));
        throw_if(count($found) !== count($want['packs']) || array_any($found, fn (array $one): bool => ! $one['fits']), new Trouble('kind'));
        $twice = array_find($found, fn (array $one, int $at): bool => array_any($found, fn (array $other, int $where): bool => $where < $at && $other['type'] === $one['type'] && $other['id'] === $one['id']));
        throw_if($twice !== null, new Trouble('addon_same', ['name' => $twice['name'] ?? '']));
        throw_if($want['world'] !== null && ! in_array($want['world'], (new Addons($server, $node))->worlds(), true), new Trouble('missing', ['name' => $want['world']], 404));
        $beta = $want['beta'] && $want['world'] !== null;
        $running = $this->power($request, $server, $node, $want['start'], $beta);
        $names = array_values(array_map(fn (array $one): string => trim("{$one['name']} {$one['version']}"), $found));
        $change->update(['about' => ['title' => $change->about['title'], 'names' => $names, 'was_running' => $running && ($want['start'] || $beta), 'whole' => $beta, 'agreed' => ['packs' => $want['packs'], 'world' => $want['world'], 'beta' => $beta, 'start' => $want['start'], 'running' => $running]] + $change->about]);
        $change->turn('waiting', ['review']);
        Activity::event('market:addons')->subject($server)->property(['names' => implode(', ', $names)])->log();

        return new JsonResponse(BrowseController::show($change->refresh(), $server, $request), 202);
    }

    /** On, off and the order for one world. */
    public function set(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'manage');
        $id = ['string', 'regex:/^[0-9a-f-]{36}$/D', 'distinct'];
        $want = $request->validate(['world' => ['required', 'string', 'max:255'], 'behavior' => ['present', 'array', 'list', 'max:200'], 'behavior.*' => $id, 'resource' => ['present', 'array', 'list', 'max:200'], 'resource.*' => $id, 'required' => ['required', 'boolean'], 'beta' => ['required', 'boolean'], 'start' => ['required', 'boolean']]);
        Busy::check($server);
        $node = $this->node($server);
        $addons = new Addons($server, $node);
        throw_unless(in_array($want['world'], $addons->worlds(), true), new Trouble('missing', ['name' => $want['world']], 404));
        $steps = $addons->change(['required' => (bool) $want['required'], 'beta' => (bool) $want['beta']] + $want);
        throw_if($steps === [], new Trouble('same'));
        $level = array_any($steps, fn (array $step): bool => $step['act'] === 'level');
        $running = $this->power($request, $server, $node, $want['start'], $level);
        if ($want['start']) {
            $steps = [...($running ? [Addons::step('stop')] : []), ...$steps, Addons::step('start')];
        }
        $change = Change::begin($server, $request->user(), 'addon_set', ['title' => $want['world'], 'names' => [$want['world']], 'was_running' => $running && $want['start'], 'whole' => $level], $steps);
        Activity::event('market:addon-set')->subject($server)->property(['names' => $want['world']])->log();

        return new JsonResponse(BrowseController::show($change->refresh(), $server, $request), 202);
    }

    public function remove(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'manage');
        $paths = $request->validate(['paths' => ['required', 'array', 'min:1', 'max:40'], 'paths.*' => ['string', 'max:1000', 'distinct']])['paths'];
        Busy::check($server);
        $addons = new Addons($server, $this->node($server));
        // Only what is listed can be named, so a path never leads anywhere else.
        $all = array_column($addons->packs(), null, 'path');
        $packs = array_map(fn (string $path): array => $all[$path] ?? throw new Trouble('missing', ['name' => mb_substr(basename($path), 0, 100)], 404), $paths);
        $names = array_map(fn (array $one): string => trim("{$one['name']} {$one['version']}"), $packs);
        $change = Change::begin($server, $request->user(), 'addon_remove', ['title' => $packs[0]['name'].(count($packs) > 1 ? ' +'.(count($packs) - 1) : ''), 'names' => $names], $addons->without($packs));
        Activity::event('market:addon-remove')->subject($server)->property(['names' => implode(', ', $names)])->log();

        return new JsonResponse(BrowseController::show($change->refresh(), $server, $request), 202);
    }

    /** Is it running, and may this person do what comes with that? */
    private function power(Request $request, Server $server, Node $node, bool $start, bool $off): bool
    {
        $running = $node->state()['running'];
        throw_if($running && $off && ! $start, new Trouble('addon_off', status: 409));
        abort_if($start && ! ($request->user()->can('control.start', $server) && (! $running || $request->user()->can('control.stop', $server))), 403);

        return $running;
    }

    private function node(Server $server): Node
    {
        $node = new Node($server);
        throw_unless(Setup::of($server, $node)->software === 'bedrock', new Trouble('kind'));

        return $node;
    }
}
