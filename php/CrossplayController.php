<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;

/** People of the Bedrock Edition on a server of the Java Edition. */
final class CrossplayController
{
    public function show(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');
        $row = Crossplay::of($server);
        // What is there stays, and can be taken off, also when the plan does not offer it any more.
        $row === null && Limits::kind($server, 'crossplay');
        $node = new Node($server);
        $setup = Setup::of($server, $node);
        $trouble = $plan = null;
        try {
            $plan = Ask::gently(fn (): array => Crossplay::plan($server, $setup, $node));
        } catch (Trouble $silent) {
            // What is there can still be shown and taken off when the makers do not answer.
            if ($row === null) {
                throw $silent;
            }
            $trouble = ['why' => $silent->why, 'values' => (object) $silent->values];
        }
        $state = $row?->state($server, $node, $plan);
        if ($state !== null && $plan !== null) {
            Look::cross($server, count(array_filter(array_column($state['files'], 'newer'))));
        }
        $at = Geyser::PLATFORMS[$plan['platform'] ?? $row->about['platform'] ?? ''] ?? null;
        $config = $at === null || $row !== null ? null : $node->text("{$at['home']}/config.yml");
        $before = $config === null ? null : Nested::value($config, 'bedrock.port');
        $user = $request->user();

        return new JsonResponse([
            'stop' => $plan['stop'] ?? null, 'trouble' => $trouble, 'on' => $state, 'java' => $plan['java'] ?? null, 'remarks' => $plan['remarks'] ?? [],
            'files' => array_map(fn (array $file): array => ['role' => $file['role'], 'title' => $file['title'], 'number' => $file['version'].($file['build'] === null ? '' : " b{$file['build']}"), 'old' => array_map(basename(...), $file['old'])], $plan['files'] ?? []),
            'ports' => Port::own($server)->map(fn (Allocation $port): array => ['id' => $port->id, 'port' => $port->port, 'host' => Port::host($port), 'notes' => (string) $port->notes, 'before' => $port->port === $before])->values(),
            'new' => Port::closed($server, $user), 'running' => $node->state()['running'], 'closed' => ! in_array('crossplay', Limits::kinds($server), true),
            'can' => ['change' => Guard::can($request, $server, 'crossplay'), 'start' => $user->can('control.start', $server), 'stop' => $user->can('control.stop', $server), 'check' => Guard::can($request, $server, 'crossplay')],
        ]);
    }

    /** Puts it there, brings it up to date, or moves it to another port: the same way each time. */
    public function set(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'crossplay');
        Limits::kind($server, 'crossplay');
        $want = $request->validate(['port' => ['present', 'nullable', 'integer', 'min:1'], 'start' => ['required', 'boolean']]);
        Busy::check($server);
        $node = new Node($server);
        $setup = Setup::of($server, $node);
        $row = Crossplay::of($server);
        // Moving away gives the port back that came with it, as taking it off does.
        abort_if($row !== null && $row->about['port']['own'] && $row->about['port']['id'] !== $want['port'] && ! $request->user()->can('allocation.delete', $server), 403);
        $plan = Crossplay::plan($server, $setup, $node);
        if ($plan['stop'] !== null) {
            throw new Trouble("cross_{$plan['stop']['why']}", $plan['stop']['values'], 409);
        }
        $user = $request->user();
        if ($want['port'] === null) {
            $closed = Port::closed($server, $user);
            abort_if($closed === 'right', 403);
            throw_if($closed !== null, new Trouble('port_none', status: 409));
        } else {
            $port = Port::own($server)->get($want['port']) ?? throw new Trouble('port_gone', status: 409);
            $lines = Properties::read($node->text('server.properties') ?? '');
            foreach (['enable-query' => 'query.port', 'enable-rcon' => 'rcon.port'] as $switch => $line) {
                throw_if(($lines[$switch] ?? '') === 'true' && ($lines[$line] ?? '') === (string) $port->port, new Trouble('port_used', ['port' => $port->port], 409));
            }
        }
        $running = $node->state()['running'];
        abort_if($want['start'] && ! ($user->can('control.start', $server) && (! $running || $user->can('control.stop', $server))), 403);
        $steps = Crossplay::steps($server, $node, $plan, ['port' => $want['port'], 'start' => $want['start'], 'running' => $running]);
        throw_unless(Crossplay::brings($steps, $row, $want['port']), new Trouble('same'));
        $names = array_map(fn (array $file): string => $file['title'].' '.$file['version'].($file['build'] === null ? '' : " b{$file['build']}"), $plan['files']);
        $change = Change::begin($server, $user, 'crossplay', ['title' => $names[0], 'names' => $names, 'was_running' => $running && $want['start'], 'renew' => $row !== null], $steps);
        Activity::event($row === null ? 'market:crossplay' : 'market:crossplay-update')->subject($server)->property(['names' => implode(', ', $names)])->log();

        return new JsonResponse(BrowseController::show($change->refresh(), $server, $request), 202);
    }

    public function off(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'crossplay');
        $want = $request->validate(['keep' => ['array', 'max:2'], 'keep.*' => ['string', 'in:via,fabric-api'], 'start' => ['required', 'boolean']]);
        Busy::check($server);
        $row = Crossplay::of($server) ?? throw new Trouble('changed', status: 409);
        $node = new Node($server);
        $running = $node->state()['running'];
        abort_if($running && ! $request->user()->can('control.stop', $server), 403);
        abort_if($want['start'] && ! $request->user()->can('control.start', $server), 403);
        // The port goes back as well: that is the panel's own right.
        abort_if($row->about['port']['own'] && ! $request->user()->can('allocation.delete', $server), 403);
        $change = Change::begin($server, $request->user(), 'uncross', ['title' => 'Geyser', 'names' => ['Geyser'], 'was_running' => $running], $row->stepsOff($node, $want['keep'] ?? [], $running, $want['start']));
        Activity::event('market:uncross')->subject($server)->log();

        return new JsonResponse(BrowseController::show($change->refresh(), $server, $request), 202);
    }

    public function check(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'crossplay');

        return new JsonResponse(['check' => (Crossplay::of($server) ?? throw new Trouble('changed', status: 409))->check($server)]);
    }
}
