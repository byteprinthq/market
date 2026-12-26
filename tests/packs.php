<?php

// The whole way of a modpack with real software: Paper with a world and plugins, a Fabric pack, an update, back again, a NeoForge pack.
// Needs Versions, a node with 4 GB to spare, Java images and the internet, and takes long: php packs.php <part>. Parts: make fabric back helper update out older neoforge middle tight clean newer
// The servers it makes are only for tests; whoever runs it says yes to Mojang's licence for them with EULA=true.
use Market\{Change, Node, Packed, Setup};
use Pterodactyl\Contracts\Servers\{CreatesServers, DeletesServers};
use Pterodactyl\Models\{Allocation, Egg, Server, User};

require __DIR__.'/ask.php';
const PLUGINS = ['LuckPerms' => 'Vebnzrzj', 'Chunky' => 'fALzjamp'];
$admin = User::query()->where('root_admin', true)->first();
$name = ($argv[1] ?? '') === 'fresh' ? 'Market packs, new' : 'Market packs';
$find = fn (): ?Server => Server::query()->where('name', $name)->first();
$server = $find();
$node = fn (): Node => new Node($find());
$do = fn (string $method, string $path, array $data = []): array => ask($admin, $find(), $method, $path, $data);
$say = fn (string $words) => print(date('H:i:s ').$words."\n");
$state = fn (): string => $node()->status()['state'];
$wait = function (string $for, int $seconds = 600) use ($state): string {
    for ($end = time() + $seconds; ($now = $state()) !== $for && time() < $end; sleep(2)) {
    }

    return $now;
};
$follow = function (array $said, int $seconds = 2400) use ($admin, $find, $say): array {
    $last = '';
    for ($end = time() + $seconds; time() < $end; sleep(2)) {
        [, $now] = ask($admin, $find(), 'GET', "/changes/{$said['id']}");
        if (! isset($now['status'])) {
            continue; // the installer of an egg is at work: the panel closes every page of the server until it is done
        }
        $line = $now['status'].' '.($now['step'] ?? '');
        if ($line !== $last) {
            $say("  $line {$now['done']}/{$now['total']}");
        }
        $last = $line;
        if (! in_array($now['status'], ['reading', 'waiting', 'running', 'undoing'], true)) {
            break;
        }
    }
    $now['trouble'] === null || $say('  '.json_encode($now['trouble'], 320));

    return $now;
};
$read = function (string $project, string $version) use ($do, $follow): array {
    [$code, $said] = $do('POST', '/packs', ['source' => 'modrinth', 'project' => $project, 'version' => $version]);
    is("read $project", 202, $code);

    return $code === 202 ? $follow($said) : exit(json_encode($said)."\n");
};
$put = function (array $review, array $wish = []) use ($do, $say, $follow): array {
    [, $plan] = $do('GET', "/packs/{$review['id']}", ['world' => $wish['world'] ?? 'along']);
    $say(json_encode(array_diff_key($plan, ['java' => 1]), 320));
    [$code, $said] = $do('POST', "/packs/{$review['id']}", $wish + ['aside' => true, 'backup' => true, 'start' => true, 'world' => 'along']);
    is('agreed', 202, $code);
    $code === 202 || exit(json_encode($said, 320)."\n");
    $began = time();
    $done = $follow($said);
    $say('  took '.(time() - $began).' s');

    return $done;
};
$log = fn (string $what): bool => str_contains($node()->text('logs/latest.log', 4_000_000) ?? '', $what);
$now = fn (): array => (fn (Setup $one): array => [$one->software, $one->game])(Setup::settle(Setup::look($find(), $node())));
$part = $argv[1] ?? '';
// The game runs only while a part needs it: these begin with a server that is on, and every part ends with one that is off.
if ($server !== null && in_array($part, ['fabric', 'neoforge', 'helper', 'middle', 'update'], true) && $state() === 'offline') {
    $node()->power('start');
    is('on to begin with', 'running', $wait('running'));
}

if ($part === 'make') {
    $egg = Egg::query()->where('name', 'Paper')->firstOrFail();
    $image = array_find($egg->docker_images, fn (string $one): bool => str_contains($one, 'java_21'));
    $server = app(CreatesServers::class)->create(['name' => 'Market packs', 'description' => 'Made by the tests of Market', 'owner_id' => $admin->id, 'egg_id' => $egg->id, 'image' => $image, 'startup' => $egg->startup,
        'environment' => ['MINECRAFT_VERSION' => '1.21.1', 'SERVER_JARFILE' => 'server.jar', 'BUILD_NUMBER' => 'latest', 'DL_PATH' => ''], 'memory' => 4096, 'swap' => 0, 'disk' => 9000, 'io' => 500, 'cpu' => 300, 'database_limit' => 0, 'allocation_limit' => 0, 'backup_limit' => 20,
        'allocation_id' => Allocation::query()->whereNull('server_id')->value('id')]);
    for ($i = 0; $i < 300 && $server->fresh()->status !== null; $i++) {
        sleep(1);
    }
    is('installed', null, $server->fresh()->status);
    getenv('EULA') === 'true' && $node()->write('eula.txt', "eula=true\n");
    $node()->write('server.properties', "level-type=minecraft\\:flat\nview-distance=4\nmotd=Before the pack\nonline-mode=false\n");
    is('it is Paper', ['paper', '1.21.1'], $now());
    foreach (PLUGINS as $name => $project) {
        [, $plan] = $do('POST', '/plan', $want = ['items' => [['source' => 'modrinth', 'project' => $project, 'type' => 'plugin']]]);
        is($name, 'done', $follow($do('POST', '/install', $want + ['key' => $plan['key']])[1])['status']);
    }
    $node()->power('start');
    is('Paper runs', 'running', $wait('running'));
    sleep(5);
    $node()->write('world/marker.txt', 'the world from before');
}
$before = function () use ($node, $now, $state, $log): void {
    is('Paper again', ['paper', '1.21.1'], $now());
    is('the world', 'the world from before', $node()->text('world/marker.txt'));
    is('the plugins', ['LuckPerms', 'chunky'], array_values(array_intersect(['LuckPerms', 'chunky'], array_map(fn ($name): string => str_replace('Chunky', 'chunky', (string) $name), array_keys($node()->folder('plugins'))))));
    is('its settings', true, str_contains($node()->text('server.properties') ?? '', 'motd=Before the pack'));
    is('it runs', 'running', $state());
};
if ($part === 'fabric') {
    // A small real pack while the server runs: everything in one go.
    $done = $put($read('H9OFWiay', '7U9BhPKK'));
    is('done', ['done', null], [$done['status'], $done['about']['note'] ?? null]);
    is('Fabric runs', [['fabric', '1.21.1'], 'running', true], [$now(), $state(), $log('Done (')]);
    is('the world came along', 'the world from before', $node()->text('world/marker.txt'));
    is('plugins put aside', true, count(array_filter(array_keys($node()->folder('')), fn ($name): bool => str_starts_with((string) $name, 'plugins_before_'))) === 1);
    is('the world as it was is kept', 1, count(array_filter(array_keys($node()->folder('')), fn ($name): bool => str_starts_with((string) $name, 'world_before_'))));
    is('known', 'Adrenaserver', $do('GET', '/installed')[1]['pack']['title'] ?? null);
}
if ($part === 'back') {
    $last = Change::query()->where('server_id', $server->id)->whereIn('kind', ['pack', 'unpack'])->latest('id')->first();
    $wait('offline', 1);
    [$code, $said] = $do('POST', "/changes/{$last->uuid}/undo");
    is('may be taken back', 202, $code);
    is('taken back', 'undone', $follow($said)['status']);
    $wait('running');
    $before();
    is('no pack', null, $do('GET', '/installed')[1]['pack']);
}
if ($part === 'update') {
    // The best known pack of all for Fabric, one version older, some things changed by hand, then the newer one.
    $done = $put($read('5FFgwNNP', 'y1Dq3GgQ'));
    is('done', 'done', $done['status']);
    is('it runs', 'running', $state());
}
if ($part === 'newer') {
    $pack = Packed::current($server);
    $mods = array_values(array_filter(array_keys($pack->files), fn ($path): bool => str_starts_with((string) $path, 'mods/')));
    $node()->power('stop');
    is('off', 'offline', $wait('offline'));
    $gone = array_find($mods, fn (string $path): bool => stripos($path, 'clumps') !== false) ?? null;
    $say('mods '.count($mods).', taken off by hand: '.($gone ?? 'none'));
    $gone === null || $node()->delete($gone);
    $node()->write('mods/readme-mine.txt', 'mine');
    $setting = array_find(array_keys($pack->files), fn ($path): bool => str_starts_with((string) $path, 'config/') && $node()->stat((string) $path) !== null);
    $say("setting changed by hand: $setting");
    $setting === null || $node()->write($setting, 'changed by hand');
    // The places for backups are full: said before anything is stopped.
    $review = $read('5FFgwNNP', 'YQpPe5Iu');
    Server::query()->whereKey($server->id)->update(['backup_limit' => 1]);
    is('no place for a backup', ['full', 409, 'backups'], [$do('GET', "/packs/{$review['id']}")[1]['no_backup'], ...(fn (array $said): array => [$said[0], $said[1]['trouble'] ?? null])($do('POST', "/packs/{$review['id']}", ['aside' => false, 'backup' => true]))]);
    Server::query()->whereKey($server->id)->update(['backup_limit' => 20]);
    $one = $review['about']['review'];
    is('an update', ['1.8.3', '1.8.4'], [$one['from'], $one['number']]);
    $say(json_encode(array_intersect_key($one, array_flip(['same', 'mine', 'missed', 'replaced', 'outdated', 'size', 'others'])), 320));
    $done = $put($review, ['aside' => false, 'backup' => false]);
    is('updated', 'done', $done['status']);
    is('it runs still', 'running', $state());
    is('what is mine stays', ['mine', $gone === null ? null : null, 'changed by hand'], [$node()->text('mods/readme-mine.txt'), $gone === null ? null : $node()->stat($gone), $setting === null ? 'changed by hand' : $node()->text($setting)]);
    is('the newer one', '1.8.4', Packed::current($server)->about['number']);
}
if ($part === 'out') {
    [$code, $plan] = $do('GET', '/pack');
    $say(json_encode($plan, 320));
    [$code, $said] = $do('POST', '/pack/out', ['software' => true, 'backup' => false, 'start' => true]);
    is('may go', 202, $code);
    is('gone', 'done', $follow($said)['status']);
    $before();
    is('no pack', null, $do('GET', '/installed')[1]['pack']);
    is('a setting somebody has changed stays', true, $node()->text('config/craftpresence.json') !== null);
    is('no mod of it is left', [], array_filter(array_keys($node()->folder('mods')), fn ($name): bool => str_ends_with((string) $name, '.jar')));
}
if ($part === 'neoforge') {
    $done = $put($read('mHMxXbIu', 'fF4SbfGc'));
    is('done', 'done', $done['status']);
    is('NeoForge runs', [['neoforge', '1.21.1'], 'running'], [$now(), $state()]);
}
if ($part === 'repair') {
    // Takes back what a broken round of "middle" left, newest first.
    foreach (Change::query()->where('server_id', $server->id)->where('kind', 'pack')->whereIn('status', ['running', 'waiting', 'failed'])->latest('id')->get() as $change) {
        $change->update(['status' => 'failed']);
        [$code, $said] = $do('POST', "/changes/{$change->uuid}/undo");
        is("undo {$change->id}", 202, $code);
        is("undone {$change->id}", 'undone', $follow($said)['status']);
    }
    $wait('running');
    $before();
}
if ($part === 'ways') {
    // What the summary says when the software cannot be changed from here. "closed" (no egg may be moved to) or "away" (Versions switched off) is set up by whoever runs this.
    $case = $argv[2] ?? 'closed';
    $review = $read(...($case === 'away' ? ['H9OFWiay', '7U9BhPKK'] : ['mHMxXbIu', 'fF4SbfGc']));
    [$code, $plan] = $do('GET', "/packs/{$review['id']}");
    is('plan', 200, $code);
    is('says what to do', $case === 'away' ? 'versions_none' : 'egg_closed', $plan['how']);
    [$code, $said] = $do('POST', "/packs/{$review['id']}", ['aside' => true, 'backup' => false, 'start' => true]);
    is('not started', [409, $plan['how']], [$code, $said['trouble'] ?? null]);
    $say($said['errors'][0]['detail'] ?? '');
    [$code, $said] = ask($admin, $find(), 'GET', '/search?source=modrinth&type=modpack&q=cobblemon');
    is('packs are still shown', [200, true], [$code, count($said['hits'] ?? []) > 0]);
    is('nothing happened', 'paper', $now()[0]);
    is('the pack is dropped', 204, $do('DELETE', "/packs/{$review['id']}")[0]);
}
if ($part === 'middle') {
    // Broken in each step: the workers are stopped there, then everything is taken back.
    foreach (array_slice($argv, 2) ?: ['stop', 'backup', 'rename', 'software', 'put', 'entry', 'book', 'start'] as $act) {
        $review = $read('H9OFWiay', '7U9BhPKK');
        [$code, $said] = $do('POST', "/packs/{$review['id']}", ['aside' => true, 'backup' => $act === 'backup', 'start' => true, 'world' => 'along']);
        is("agreed ($act)", 202, $code);
        $change = Change::query()->where('uuid', $said['id'])->first();
        for ($end = time() + 600; time() < $end; usleep(150_000)) {
            $at = $change->steps()->where('done', false)->value('act');
            if ($at === $act || ($at === null && $change->steps()->exists())) {
                break;
            }
        }
        // As if this step had gone wrong for good.
        for ($end = time() + 60; time() < $end; usleep(100_000)) {
            $lock = Illuminate\Support\Facades\Cache::lock("market:work:{$change->id}", 75);
            if ($lock->get()) {
                $change->refresh()->update(['status' => 'failed', 'trouble' => ['why' => 'unknown', 'values' => (object) []]]);
                $lock->release();
                break;
            }
        }
        $say("broken at $at");
        [$code, $said] = $do('POST', "/changes/{$change->uuid}/undo");
        is("undo ($act)", 202, $code);
        $end = $follow($said)['status'];
        is("undone ($act)", 'undone', $end);
        if ($end !== 'undone') {
            break; // the next round would only pile up on this one
        }
        $wait('running');
        $before();
        is("nothing left over ($act)", [], array_values(array_filter(array_map(strval(...), array_keys($node()->folder(''))), fn (string $name): bool => str_starts_with($name, 'plugins_') || $name === 'fabric-server-launch.jar')));
    }
}
if ($part === 'older') {
    // The world is made to be from a newer game: it must not be opened.
    $node()->power('stop');
    $wait('offline');
    $temp = tempnam('/tmp', 'level');
    $node()->fetch('world/level.dat', $temp, 5_000_000);
    $data = gzdecode((string) file_get_contents($temp));
    $newer = str_replace("\x08\x00\x04Name\x00\x061.21.1", "\x08\x00\x04Name\x00\x061.21.8", $data, $times);
    is('the world says its version', 1, $times);
    file_put_contents("$temp.new", gzencode($newer));
    $node()->send("$temp.new", 'world/level.dat');
    $review = $read('H9OFWiay', '7U9BhPKK');
    [, $plan] = $do('GET', "/packs/{$review['id']}", ['world' => 'along']);
    is('said', [true, '1.21.8'], [$plan['older'], $plan['held']]);
    is('not opened', [409, 'older'], (fn (array $said): array => [$said[0], $said[1]['trouble'] ?? null])($do('POST', "/packs/{$review['id']}", ['aside' => true, 'backup' => false, 'start' => true, 'world' => 'along'])));
    $done = $put($review, ['world' => 'fresh', 'backup' => false]);
    is('a new world', ['done', 'running', null], [$done['status'], $state(), $node()->stat('world/marker.txt')]);
    $kept = array_find(array_map(strval(...), array_keys($node()->folder(''))), fn (string $name): bool => str_starts_with($name, 'world_before_'));
    is('the old one is kept', 'the world from before', $node()->text("$kept/marker.txt"));
    is('taken back', 'undone', $follow($do('POST', "/changes/{$done['id']}/undo")[1])['status']);
    $node()->power('stop');
    $wait('offline');
    is('as before', 'the world from before', $node()->text('world/marker.txt'));
    $node()->send($temp, 'world/level.dat');
    $node()->power('start');
    $wait('running');
}
if ($part === 'tight') {
    Server::query()->whereKey($server->id)->update(['memory' => 1024]);
    $review = $read('5FFgwNNP', 'YQpPe5Iu');
    [, $plan] = $do('GET', "/packs/{$review['id']}");
    $say(json_encode($plan['memory']));
    is('too large', [true, 409, 'tight'], [$plan['memory']['tight'], ...(fn (array $said): array => [$said[0], $said[1]['trouble'] ?? null])($do('POST', "/packs/{$review['id']}", ['aside' => true, 'backup' => false]))]);
    is('nothing happened', 'review', $do('GET', "/changes/{$review['id']}")[1]['status']);
    $do('DELETE', "/packs/{$review['id']}");
    Server::query()->whereKey($server->id)->update(['memory' => 4096]);
}
if ($part === 'helper') {
    // The rights of Versions count for whoever agrees to a pack, also when Market would let them.
    $person = User::query()->forceCreate(['uuid' => (string) Illuminate\Support\Str::uuid(), 'username' => 'market-packs', 'email' => 'market-packs@example.test', 'name_first' => 'M', 'name_last' => 'P', 'password' => bcrypt(Illuminate\Support\Str::random(30)), 'language' => 'en', 'root_admin' => false]);
    $sub = Pterodactyl\Models\Subuser::query()->forceCreate(['user_id' => $person->id, 'server_id' => $server->id, 'permissions' => []]);
    $with = function (string ...$more) use ($sub): void { $sub->forceFill(['permissions' => ['websocket.connect', 'ext.market.view', 'ext.market.packs', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', ...$more]])->save(); };
    $try = fn (string $id): array => (fn (array $plan, array $said): array => [count($plan[1]['rights'] ?? []) > 0, $said[0]])(ask($person, $find(), 'GET', "/packs/$id"), ask($person, $find(), 'POST', "/packs/$id", ['aside' => true, 'backup' => false, 'start' => false]));
    try {
        $with();
        [$code, $said] = ask($person, $find(), 'POST', '/packs', ['source' => 'modrinth', 'project' => 'H9OFWiay', 'version' => '7U9BhPKK']);
        is('may read a pack', 202, $code);
        $follow($said);
        is('not without Versions', [true, 403], $try($said['id']));
        $with('ext.versions.view', 'ext.versions.change');
        is('not without stopping', [true, 403], $try($said['id']));
        is('no backup', 403, ask($person, $find(), 'POST', "/packs/{$said['id']}", ['aside' => true, 'backup' => true])[0]);
        is('nothing happened', 'review', $do('GET', "/changes/{$said['id']}")[1]['status']);
        $with('ext.versions.view', 'ext.versions.change', 'control.stop', 'file.archive', 'startup.update', 'startup.docker-image', 'settings.reinstall');
        is('no start', 403, ask($person, $find(), 'POST', "/packs/{$said['id']}", ['aside' => true, 'backup' => false, 'start' => true])[0]);
        // A server that runs is started again when something fails, so changing its software asks for that right too.
        is('and not without it either', [true, 403], $try($said['id']));
        $with('ext.versions.view', 'ext.versions.change', 'control.stop', 'control.start', 'file.archive', 'startup.update', 'startup.docker-image', 'settings.reinstall');
        is('nothing is missing', [], ask($person, $find(), 'GET', "/packs/{$said['id']}")[1]['rights']);
        // Agreed to, and then the right is taken away before the software is changed.
        [$code, $now] = ask($person, $find(), 'POST', "/packs/{$said['id']}", ['aside' => true, 'backup' => false, 'start' => false]);
        is('with every right', 202, $code);
        $with('control.stop');
        $now = $follow($now);
        is('the right counts when it happens', ['failed', 'software_rights'], [$now['status'], $now['trouble']['why'] ?? null]);
        // The software was not touched, so taking it back moves only files. Had it been changed, the right for it would be asked for first.
        $step = Change::query()->where('uuid', $now['id'])->first()->steps()->where('act', 'software')->first();
        $data = $step->data;
        $step->forceFill(['data' => ['id' => 1] + $data])->save();
        is('may not take the software back alone', 403, ask($person, $find(), 'POST', "/changes/{$now['id']}/undo")[0]);
        $step->forceFill(['data' => $data])->save();
        is('the owner takes it back', 'undone', $follow($do('POST', "/changes/{$now['id']}/undo")[1])['status']);
        $wait('running');
        $before();
    } finally {
        $sub->delete();
        $person->delete();
    }
}
if ($part === 'resume') {
    // The panel was stopped in the middle of a pack for NeoForge, and is there again.
    $last = Change::query()->where('server_id', $server->id)->latest('id')->first();
    $say("found it {$last->status}, {$last->steps()->where('done', true)->count()} of {$last->steps()->count()} done");
    $done = $follow(['id' => $last->uuid]);
    if (($done['trouble']['why'] ?? null) === 'backup') {
        // The node was stopped too, and its backup with it: said after a while, and a press makes a new one.
        [$code, $said] = $do('POST', "/changes/{$last->uuid}/on");
        is('may go on', 202, $code);
        $done = $follow($said);
    }
    is('went on', 'done', $done['status']);
    is('NeoForge runs', [['neoforge', '1.21.1'], 'running'], [$now(), $state()]);
}
if ($part === 'fresh') {
    // A server nobody ever started, with a newer Paper than the pack is for: there is no world to protect, so nothing may stand in the way.
    $of = Server::query()->where('name', 'Market packs')->firstOrFail();
    $server = app(CreatesServers::class)->create(['name' => $name, 'description' => 'Made by the tests of Market', 'owner_id' => $admin->id, 'egg_id' => $of->egg_id, 'image' => $of->image, 'startup' => $of->startup,
        'environment' => ['MINECRAFT_VERSION' => '1.21.8', 'SERVER_JARFILE' => 'server.jar', 'BUILD_NUMBER' => 'latest', 'DL_PATH' => ''], 'memory' => 4096, 'swap' => 0, 'disk' => 9000, 'io' => 500, 'cpu' => 300, 'database_limit' => 0, 'allocation_limit' => 0, 'backup_limit' => 0,
        'allocation_id' => Allocation::query()->whereNull('server_id')->value('id')]);
    try {
        for ($i = 0; $i < 300 && $server->fresh()->status !== null; $i++) {
            sleep(1);
        }
        is('it is Paper', ['paper', '1.21.8'], $now());
        getenv('EULA') === 'true' && $node()->write('eula.txt', "eula=true\n");
        $review = $read('H9OFWiay', '7U9BhPKK');
        [, $plan] = $do('GET', "/packs/{$review['id']}");
        is('no word of an older world', [false, [], 'off'], [$plan['older'], $plan['stops'], $plan['no_backup']]);
        $done = $put($review, ['backup' => false]);
        is('it runs', ['done', ['fabric', '1.21.1'], 'running'], [$done['status'], $now(), $state()]);
        is('taken back', 'undone', $follow($do('POST', "/changes/{$done['id']}/undo")[1])['status']);
        is('Paper again', ['paper', '1.21.8'], $now());
    } finally {
        $node()->power('stop'); // it goes with: packs.php clean
    }
}
if ($part === 'clean') {
    Server::query()->whereIn('name', ['Market packs', 'Market packs, new'])->get()->each(fn (Server $one) => app(DeletesServers::class)->withForce()->delete($one));
}
if (($server = $find()) !== null && $state() !== 'offline') {
    $node()->power('stop');
    $wait('offline', 120);
}
finish();
