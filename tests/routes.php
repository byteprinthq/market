<?php

// Every route, asked by an administrator, by people with some rights, by a stranger and by nobody, and with wrong input.
// Needs a panel with Market and a node that answers: php routes.php. Makes a server of its own and deletes it again.
use Market\{Addons, Change, Node, Setup};
use Pterodactyl\Models\{Subuser, User};
use Pterodactyl\Contracts\Servers\DeletesServers;

require __DIR__.'/ask.php';
$admin = User::query()->where('root_admin', true)->first();
// What a run that broke off has left would be half changed.
($old = Pterodactyl\Models\Server::query()->where('name', 'Market routes')->first()) === null || app(DeletesServers::class)->withForce()->delete($old);
$server = own('Market routes');
$node = new Node($server);
Setup::choose($server, 'paper', '1.21.4');

// What a run that broke off has left
foreach (User::query()->where('username', 'like', 'market-%')->get() as $person) {
    Subuser::query()->where('user_id', $person->id)->delete();
    $person->delete();
}
$people = [];
$rights = ['none' => [], 'files' => ['file.read'], 'look' => ['ext.market.view', 'file.read'], 'half' => ['ext.market.view', 'ext.market.install', 'ext.market.manage', 'ext.market.packs', 'file.read'],
    'installer' => ['ext.market.view', 'ext.market.install', 'file.read', 'file.create', 'file.update'], 'manager' => ['ext.market.view', 'ext.market.manage', 'file.read', 'file.update', 'file.delete'],
    'crosser' => ['ext.market.view', 'ext.market.crossplay', 'file.read', 'file.create', 'file.update', 'file.delete']];
foreach ($rights as $name => $list) {
    $person = User::query()->forceCreate(['uuid' => (string) Illuminate\Support\Str::uuid(), 'username' => "market-$name", 'email' => "market-$name@example.test", 'name_first' => 'M', 'name_last' => $name, 'password' => bcrypt(Illuminate\Support\Str::random(30)), 'language' => 'en', 'root_admin' => false]);
    Subuser::query()->forceCreate(['user_id' => $person->id, 'server_id' => $server->id, 'permissions' => $list]);
    $people[$name] = $person;
}
$stranger = User::query()->forceCreate(['uuid' => (string) Illuminate\Support\Str::uuid(), 'username' => 'market-stranger', 'email' => 'market-stranger@example.test', 'name_first' => 'M', 'name_last' => 'S', 'password' => bcrypt(Illuminate\Support\Str::random(30)), 'language' => 'en', 'root_admin' => false]);

$id = '00000000-0000-4000-8000-000000000000';
$from = ['source' => 'modrinth', 'type' => 'plugin'];
$wanted = ['items' => [['source' => 'modrinth', 'project' => 'fALzjamp', 'type' => 'plugin']]];
$routes = [
    ['view', 'GET', '/'], ['view', 'GET', '/games'], ['view', 'GET', '/filters', $from], ['view', 'GET', '/search', $from + ['q' => 'chunky']], ['view', 'GET', '/project', $from + ['id' => 'fALzjamp']],
    ['view', 'GET', '/versions', $from + ['id' => 'fALzjamp']], ['view', 'GET', '/installed'], ['read', 'POST', '/identify'], ['view', 'GET', '/updates'], ['view', 'GET', '/changes'], ['view', 'GET', "/changes/$id", [], 404],
    ['install', 'PUT', '/setup', ['software' => 'paper', 'game' => '1.21.4']], ['install', 'POST', '/plan', $wanted], ['install', 'POST', '/install', $wanted + ['key' => str_repeat('0', 64)], 409],
    ['manage', 'POST', '/remove', ['paths' => ['plugins/none.jar']], 404], ['manage', 'POST', '/switch', ['path' => 'plugins/none.jar', 'on' => false], 404],
    ['packs', 'POST', '/packs', ['source' => 'modrinth', 'project' => 'x'], 422], ['packs', 'POST', "/packs/$id", ['aside' => true, 'backup' => false], 404], ['view', 'DELETE', "/packs/$id", [], 404],
    ['packs', 'GET', "/packs/$id", [], 404], ['packs', 'GET', '/pack', [], 404], ['packs', 'POST', '/pack/out', ['software' => false, 'backup' => false], 404], ['view', 'GET', '/worlds'], ['view', 'GET', '/inside', ['source' => 'modrinth', 'type' => 'modpack', 'id' => '1KVo5zza', 'version' => 'x'], 422],
    ['view', 'GET', '/crossplay'], ['crossplay', 'POST', '/crossplay', ['port' => null, 'start' => false], 409], ['crossplay', 'POST', '/crossplay', ['port' => 1, 'start' => false], 409], ['crossplay', 'POST', '/crossplay', ['port' => '../1', 'start' => false], 422],
    ['crossplay', 'POST', '/crossplay/off', ['start' => false], 409], ['crossplay', 'POST', '/crossplay/off', ['start' => false, 'keep' => ['../plugins']], 422], ['crossplay', 'POST', '/crossplay/check', [], 409],
    // This is a Java server: what is for Bedrock is refused there.
    ['view', 'GET', '/addons', [], 422], ['install', 'POST', '/addons/upload', [], 422], ['install', 'POST', '/addons', ['folder' => '.market/in-0123456789abcdef', 'file' => 'a.mcpack'], 409], ['install', 'POST', '/addons', ['folder' => '../x', 'file' => 'a.mcpack'], 422],
    ['install', 'POST', "/addons/$id", ['packs' => ['0123456789ab'], 'world' => null, 'beta' => false, 'start' => false], 404], ['manage', 'PUT', '/addons', ['world' => 'x', 'behavior' => [], 'resource' => [], 'required' => false, 'beta' => false, 'start' => false], 422],
    ['manage', 'POST', '/addons/remove', ['paths' => ['behavior_packs/x']], 422],
    ['view', 'GET', '/merged'], ['install', 'POST', '/merged', ['packs' => []], 422], ['install', 'POST', '/merged', ['packs' => [['source' => 'hangar', 'project' => 'x']]], 422], ['install', 'POST', '/merged', ['packs' => array_fill(0, 11, ['source' => 'modrinth', 'project' => 'x'])], 422],
    ['view', 'POST', "/changes/$id/cancel", [], 404], ['manage', 'POST', '/switch', ['paths' => ['plugins/none.jar', '../server.properties'], 'on' => false], 404], ['manage', 'POST', '/switch', ['on' => false], 422],
    ['view', 'GET', '/kept'], ['packs', 'DELETE', '/kept', ['name' => 'plugins_before_1'], 404], ['view', 'POST', "/changes/$id/undo", [], 404], ['view', 'POST', "/changes/$id/on", [], 404],
];
$may = ['none' => [], 'files' => [], 'look' => ['view'], 'half' => ['view'], 'installer' => ['view', 'read', 'install'], 'manager' => ['view', 'read', 'manage'], 'crosser' => ['view', 'crossplay']];
foreach ($routes as $route) {
    [$right, $method, $path, $data, $want] = $route + [3 => [], 4 => null];
    is("admin $method $path", $want ?? 200, ask($admin, $server, $method, $path, $data)[0]);
    is("nobody $method $path", 401, ask(null, $server, $method, $path, $data)[0]);
    is("stranger $method $path", 404, ask($stranger, $server, $method, $path, $data)[0]);
    foreach ($people as $name => $person) {
        is("$name $method $path", in_array($right, $may[$name], true) ? ($want ?? 200) : 403, ask($person, $server, $method, $path, $data)[0]);
    }
}
foreach (['none' => false, 'files' => false, 'look' => true] as $name => $here) {
    is("menu for $name", $here, ask($people[$name], $server, 'GET', '/here')[1]['here']);
}

// A pack may have brought the server to an egg the owner did not name, or one without a word of Minecraft: the way back must stay open.
$egg = fn (string $name, string $startup): Pterodactyl\Models\Server => tap($server->fresh(), fn ($one) => $one->forceFill(['startup' => $startup])->setRelation('egg', (new Pterodactyl\Models\Egg)->forceFill(['name' => $name, 'features' => null])));
is('the egg of Quilt', true, Setup::concerns($egg('Quilt', 'java -Xms128M -jar {{SERVER_JARFILE}} nogui')));
is('another game', false, Setup::concerns($other = $egg('Other game', './run')));
$led = Change::query()->create(['uuid' => (string) Illuminate\Support\Str::uuid(), 'server_id' => $server->id, 'user_id' => $admin->id, 'kind' => 'pack', 'status' => 'failed', 'about' => ['title' => 'Led', 'names' => ['Led']]]);
is('a pack led it there', true, Setup::concerns($other));
$led->update(['status' => 'undone']);
is('and back again', false, Setup::concerns($other));
$led->delete();

// Folders put aside whole: only names Market and Versions give, with their size, and gone when asked for
$world = Setup::of($server)->world;
foreach (["{$world}_before_7/region/a.mca" => 700, "{$world}_nether_before_7/DIM-1/region/b.mca" => 30, 'plugins_before_9/x.jar' => 5, 'mods_pack_2/y.jar' => 6, 'notes_before_3/z.txt' => 9, "{$world}_pack_1/z.txt" => 9, 'plugins_before_x/z.txt' => 9] as $path => $size) {
    $node->write($path, str_repeat('x', $size));
}
$kept = array_column(ask($admin, $server, 'GET', '/kept')[1]['kept'], null, 'name');
ksort($kept);
is('the kept folders and their size', ['mods_pack_2' => 6, 'plugins_before_9' => 5, "{$world}_before_7" => 700, "{$world}_nether_before_7" => 30], array_map(fn (array $one): ?int => $one['size'], $kept));
is('none is needed any more', [], array_filter(array_column($kept, 'needed')));
is('somebody who only looks sees them without the offer', false, ask($people['look'], $server, 'GET', '/kept')[1]['may']);
foreach (['notes_before_3', 'plugins_before_x', "{$world}_pack_1", 'plugins', '../plugins_before_9', 'plugins_before_9/x.jar'] as $name) {
    is('not ours: '.json_encode($name), 404, ask($admin, $server, 'DELETE', '/kept', ['name' => $name])[0]);
}
is('without a name', 422, ask($admin, $server, 'DELETE', '/kept')[0]);
is('deleted', 204, ask($admin, $server, 'DELETE', '/kept', ['name' => "{$world}_before_7"])[0]);
$left = (new Node($server))->folder('');
is('only that one is gone', [false, true, true, true], [isset($left["{$world}_before_7"]), isset($left["{$world}_nether_before_7"]), isset($left['plugins_before_9']), isset($left['notes_before_3'])]);

// Wrong input
$long = str_repeat('x', 1100);
foreach ([
    ['GET', '/search', ['source' => 'nowhere'] + $from], ['GET', '/search', ['source' => ['x']] + $from], ['GET', '/search', ['type' => 'x'] + $from], ['GET', '/search', $from + ['q' => $long]], ['GET', '/search', $from + ['sort' => 'x']], ['GET', '/search', $from + ['tag' => 'a"]']], ['GET', '/search', $from + ['page' => 0]], ['GET', '/search', $from + ['page' => 'x']], ['GET', '/search', ['game' => '1.21;x'] + $from], ['GET', '/search', ['loader' => 'paper'] + $from], ['GET', '/inside', ['source' => 'modrinth', 'type' => 'modpack', 'id' => '../x', 'version' => 'x']],
    ['GET', '/project', $from], ['GET', '/project', $from + ['id' => '../user']], ['GET', '/project', $from + ['id' => 'a/b']], ['GET', '/project', $from + ['id' => "a\n"]], ['GET', '/version', $from + ['id' => 'fALzjamp', 'version' => '../x']],
    ['PUT', '/setup', ['software' => 'x', 'game' => null]], ['PUT', '/setup', ['software' => 'paper', 'game' => '1.21.4; rm']], ['PUT', '/setup', []],
    ['POST', '/plan', []], ['POST', '/plan', ['items' => 'x']], ['POST', '/plan', ['items' => [['source' => 'modrinth', 'project' => '../x', 'type' => 'plugin']]]], ['POST', '/plan', ['items' => [['source' => 'modrinth', 'project' => 'x', 'type' => 'modpack']]]], ['POST', '/plan', ['items' => array_fill(0, 31, $wanted['items'][0])]],
    ['POST', '/install', $wanted], ['POST', '/remove', []], ['POST', '/remove', ['paths' => [$long]]], ['POST', '/remove', ['paths' => 'x']], ['POST', '/switch', ['path' => 'x']],
    ['POST', '/packs', ['source' => 'hangar', 'project' => 'x']], ['POST', '/packs', ['source' => 'modrinth', 'project' => '../x']],
] as $at => [$method, $path, $data]) {
    is("wrong $at $method $path", 422, ask($admin, $server, $method, $path, $data)[0]);
}

// Only what Market lists can be named
$node->write('plugins/mine.jar', 'x');
$node->write('secret.txt', 'x');
foreach (['secret.txt', '../secret.txt', 'plugins/../secret.txt', '/plugins/mine.jar', 'plugins/', '.market', 'server.properties', 'world'] as $path) {
    is("remove $path", 404, ask($admin, $server, 'POST', '/remove', ['paths' => [$path]])[0]);
    is("switch $path", 404, ask($admin, $server, 'POST', '/switch', ['path' => $path, 'on' => false])[0]);
}

// Something deleted outside of Market is no longer called installed
Market\Known::keep($server->id, 'plugins/gone.jar', ['size' => 1, 'modified' => 'x', 'sha1' => str_repeat('1', 40), 'origin' => ['source' => 'modrinth', 'project' => 'fALzjamp', 'number' => '1']]);
$kept = fn (): array => Market\Known::query()->where('server_id', $server->id)->orderBy('id')->get()->toArray();
$before = $kept();
$said = array_map(fn ($who): bool => ask($who, $server, 'GET', '/installed')[1]['tidy'], [$people['look'], $people['manager'], $admin]);
ask($people['look'], $server, 'GET', '/updates', ['again' => 1]);
is('looking changes nothing', $before, $kept());
is('who may set the reading off', [false, true, true], $said);
ask($admin, $server, 'POST', '/identify');
Setup::choose($server, 'fabric', '1.21.4');
ask($admin, $server, 'POST', '/identify');
is('another software for a moment forgets nothing', true, Market\Known::at($server->id, 'plugins/mine.jar') !== null);
Setup::choose($server, 'paper', '1.21.4');
is('what is there stays known', true, Market\Known::at($server->id, 'plugins/mine.jar') !== null);
is('forgotten', null, Market\Known::at($server->id, 'plugins/gone.jar'));

// A change of another server is not found here, and taking back needs the right of its kind
[$code, $off] = ask($people['manager'], $server, 'POST', '/switch', ['path' => 'plugins/mine.jar', 'on' => false]);
is('a manager may switch', 202, $code);
$off = settled($admin, $server, $off);
// What was read and waits for a yes is dropped only by those who could give it.
$waits = Change::query()->create(['uuid' => (string) Illuminate\Support\Str::uuid(), 'server_id' => $server->id, 'user_id' => $admin->id, 'kind' => 'pack', 'status' => 'review', 'about' => ['title' => 'x', 'names' => []]]);
foreach (['none', 'files', 'look', 'half', 'installer', 'manager', 'crosser'] as $name) {
    is("$name does not drop a pack that waits", 403, ask($people[$name], $server, 'DELETE', "/packs/$waits->uuid")[0]);
}
is('an administrator does', 204, ask($admin, $server, 'DELETE', "/packs/$waits->uuid")[0]);
is('switched off', ['done', true], [$off['status'], $node->stat('plugins/mine.jar.disabled') !== null]);
is('an installer may not take it back', 403, ask($people['installer'], $server, 'POST', "/changes/{$off['id']}/undo")[0]);
$other = Pterodactyl\Models\Server::query()->where('name', 'Survival')->first() ?? Pterodactyl\Models\Server::query()->whereKeyNot($server->id)->firstOrFail();
is('not from another server', 404, ask($admin, $other, 'GET', "/changes/{$off['id']}")[0]);
is('not undone from another server', 404, ask($admin, $other, 'POST', "/changes/{$off['id']}/undo")[0]);
is('taken back by the manager', 202, ask($people['manager'], $server, 'POST', "/changes/{$off['id']}/undo")[0]);
is('back', 'undone', settled($admin, $server, $off)['status']);
is('not twice', 409, ask($admin, $server, 'POST', "/changes/{$off['id']}/undo")[0]);
is('in the log', true, Pterodactyl\Models\ActivityLog::query()->whereIn('event', ['market:off', 'market:undo'])->count() >= 2);

// Stopped inside of a step: the old file is already aside, the new one never came
$node->write('plugins/half.jar', 'old one');
$half = Change::begin($server, $admin, 'update', ['title' => 'Half', 'names' => ['Half']], [
    ['act' => 'rename', 'path' => 'plugins/mine.jar', 'data' => ['to' => 'plugins/mine.jar.disabled']],
    ['act' => 'put', 'path' => 'plugins/half-2.jar', 'data' => ['title' => 'Half', 'url' => 'https://cdn.modrinth.com/data/none/none.jar', 'size' => 3, 'sums' => ['sha1' => str_repeat('0', 40)], 'old' => ['plugins/half.jar'], 'origin' => null]],
]);
$stopped = settled($admin, $server, ['id' => $half->uuid]);
is('stopped', ['failed', 1, 2, 'old one'], [$stopped['status'], $stopped['done'], $stopped['total'], $node->text('plugins/half.jar')]);
$node->move('plugins/half.jar', $half->home('old/plugins/half.jar'));
$half->steps()->where('act', 'put')->first()->note(['was' => ['plugins/half.jar' => null]]);
is('goes on and stops again', 'failed', settled($admin, $server, ask($admin, $server, 'POST', "/changes/{$half->uuid}/on")[1])['status']);
is('half taken back', 'undone', settled($admin, $server, ask($admin, $server, 'POST', "/changes/{$half->uuid}/undo")[1])['status']);
is('as before', ['old one', 'x', null, null], [$node->text('plugins/half.jar'), $node->text('plugins/mine.jar'), $node->stat('plugins/mine.jar.disabled'), $node->stat('plugins/half-2.jar')]);

// A job that was lost is picked up again
$lost = Change::begin($server, $admin, 'switch', ['title' => 'Lost', 'names' => ['Lost'], 'on' => false], []);
settled($admin, $server, ['id' => $lost->uuid]);
$lost->plan([['act' => 'rename', 'path' => 'plugins/mine.jar', 'data' => ['to' => 'plugins/mine.jar.disabled']]]);
Change::query()->whereKey($lost->id)->update(['status' => 'running', 'updated_at' => now()->subMinutes(5)]);
is('one at a time', 409, ask($admin, $server, 'POST', '/remove', ['paths' => ['plugins/half.jar']])[0]);
Illuminate\Support\Facades\Artisan::call('market:revive');
is('revived', 'done', settled($admin, $server, ['id' => $lost->uuid])['status']);

// A pack put here by Market 1.0, which kept no list of its files: written down as that version did, then taken off with this one.
$node->write('mods/old-one.jar', 'a mod');
$node->write('config/old-one.json', '{}');
$old = Change::query()->create(['uuid' => (string) Illuminate\Support\Str::uuid(), 'server_id' => $server->id, 'user_id' => $admin->id, 'kind' => 'pack', 'status' => 'done', 'kept' => false, 'about' => [
    'title' => 'Old pack', 'names' => ['Old pack 1.0'], 'icon' => null, 'project' => 'AAAAAAAA', 'number' => '1.0', 'pack' => ['url' => '', 'sums' => []], 'review' => ['game' => '1.21.4', 'loader' => 'fabric', 'files' => 1]]]);
$old->plan([
    ['act' => 'put', 'path' => 'mods/old-one.jar', 'data' => ['title' => 'old-one.jar', 'url' => 'https://cdn.modrinth.com/data/BBBBBBBB/versions/CCCCCCCC/old-one.jar', 'size' => 5, 'sums' => ['sha1' => sha1('a mod')], 'pack' => true, 'old' => [], 'origin' => null]],
    ['act' => 'entry', 'path' => 'config/old-one.json', 'data' => ['title' => 'old-one.json', 'at' => 0, 'size' => 2, 'old' => [], 'origin' => null]],
]);
$old->steps()->update(['done' => true]);
$pack = fn (): ?array => ask($admin, $server, 'GET', '/installed')[1]['pack'];
is('a pack of Market 1.0', ['Old pack', '1.0', 2], [$pack()['title'] ?? null, $pack()['number'] ?? null, $pack()['files'] ?? null]);
is('asked twice, written down once', 1, Market\Packed::query()->where('server_id', $server->id)->count());
is('what taking it off means', 200, ask($admin, $server, 'GET', '/pack')[0]);
$off = settled($admin, $server, ask($admin, $server, 'POST', '/pack/out', ['software' => false, 'backup' => false, 'start' => false])[1]);
is('taken off: its mod, not a setting nobody can vouch for', ['done', null, '{}', null], [$off['status'], (new Node($server))->stat('mods/old-one.jar'), (new Node($server))->text('config/old-one.json'), $pack()]);
$back = settled($admin, $server, ask($admin, $server, 'POST', "/changes/{$off['id']}/undo")[1]);
is('and back', ['undone', 'a mod', 'Old pack'], [$back['status'], (new Node($server))->text('mods/old-one.jar'), $pack()['title'] ?? null]);

// Crossplay on a port that came with it: moving away gives that port back, and that is a right of its own.
$port = Pterodactyl\Models\Allocation::query()->whereNull('server_id')->orderByDesc('id')->firstOrFail();
$port->update(['server_id' => $server->id]);
$cross = Market\Crossplay::query()->create(['server_id' => $server->id, 'about' => ['platform' => 'spigot', 'files' => [], 'folders' => [], 'port' => ['id' => $port->id, 'number' => $port->port, 'own' => true], 'config' => ['path' => 'plugins/Geyser-Spigot/config.yml', 'was' => []], 'check' => null]]);
foreach ([null, 1] as $to) {
    is('no other port without the right for the old one: '.json_encode($to), [403, $server->id], [ask($people['crosser'], $server, 'POST', '/crossplay', ['port' => $to, 'start' => false])[0], $port->fresh()->server_id]);
}

// Going on does what is left, so it needs the rights for that: somebody else may have begun it.
$begun = fn (string $kind, array $steps, array $about = []): Change => tap(Change::query()->create(['uuid' => (string) Illuminate\Support\Str::uuid(), 'server_id' => $server->id, 'user_id' => $admin->id, 'kind' => $kind, 'status' => 'failed', 'about' => $about + ['title' => 'x', 'names' => ['x']]]), fn (Change $change) => $change->plan($steps));
foreach ([
    'a new port' => ['crosser', 'crossplay', [Addons::step('port', data: ['id' => null, 'own' => false])], []], 'a port that goes' => ['crosser', 'uncross', [Addons::step('port', data: ['id' => $port->id, 'off' => true])], []],
    'a start' => ['manager', 'addon_set', [Addons::step('start')], []], 'a start that was agreed to' => ['installer', 'addons', [], ['agreed' => ['packs' => [], 'world' => null, 'beta' => false, 'start' => true, 'running' => false]]],
] as $name => [$who, $kind, $steps, $about]) {
    $change = $begun($kind, $steps, $about);
    is("not going on without the right: $name", [403, 'failed'], [ask($people[$who], $server, 'POST', "/changes/{$change->uuid}/on")[0], $change->fresh()->status]);
    $change->delete();
}

// It ran when the add-ons were set. Whoever may not start it takes them back, and it stays off.
is('off', 'offline', (new Node($server))->status()['state']);
$set = $begun('addon_set', [], ['was_running' => true]);
$set->update(['status' => 'done']);
is('taken back', 'undone', settled($admin, $server, ask($people['manager'], $server, 'POST', "/changes/{$set->uuid}/undo")[1])['status']);
sleep(3);
is('and not started by that', [false, 'offline'], [isset($set->fresh()->about['started']), (new Node($server))->status()['state']]);

// Taken off, its port given back, and nobody may have it again: everything else comes back all the same, and the page is told.
$server->forceFill(['allocation_limit' => 2])->save();
$node = new Node($server);
$node->write('plugins/geyser-test.jar', 'geyser');
$cut = Change::begin($server, $admin, 'uncross', ['title' => 'Geyser', 'names' => ['Geyser']], [Addons::step('aside', 'plugins/geyser-test.jar'), Addons::step('cross', data: ['off' => true]), Addons::step('port', data: ['off' => true, 'id' => $port->id])]);
is('taken off', ['done', null, null], [settled($admin, $server, ['id' => $cut->uuid])['status'], $port->fresh()->server_id, Market\Crossplay::of($server)]);
$server->forceFill(['allocation_limit' => 1])->save();
$back = settled($admin, $server, ask($admin, $server, 'POST', "/changes/{$cut->uuid}/undo")[1]);
is('back without its port', ['undone', 'port', 'geyser', null, $port->id], [$back['status'], $back['about']['note'] ?? null, (new Node($server))->text('plugins/geyser-test.jar'), $port->fresh()->server_id, Market\Crossplay::of($server)?->about['port']['id']]);

// Asked while a change writes the row anew: the answer does not bring the old one back.
$asked = Market\Crossplay::of($server);
$new = Market\Crossplay::of($server);
$new->update(['about' => ['files' => ['geyser' => ['path' => 'plugins/new.jar']]] + $new->about]);
$asked->check($server);
is('new files stay', ['plugins/new.jar', false], [Market\Crossplay::of($server)->about['files']['geyser']['path'] ?? null, Market\Crossplay::of($server)->about['check']['ok'] ?? null]);
$new->update(['about' => ['port' => ['id' => 0, 'number' => 1, 'own' => true], 'check' => null] + $new->about]);
$asked->check($server);
is('and so does a new port, which was not asked', [0, null], [Market\Crossplay::of($server)->about['port']['id'], Market\Crossplay::of($server)->about['check']]);

// A worker that ends between giving a port back and writing that down: either both have happened, or neither.
$server->forceFill(['allocation_limit' => 2])->save();
$port->refresh()->update(['server_id' => $server->id, 'notes' => 'Bedrock']);
$cut = Change::query()->create(['uuid' => (string) Illuminate\Support\Str::uuid(), 'server_id' => $server->id, 'user_id' => $admin->id, 'kind' => 'uncross', 'status' => 'running', 'about' => ['title' => 'x', 'names' => []]]);
$cut->plan([Addons::step('port', data: ['off' => true, 'id' => $port->id])]);
$dies = true;
Market\Step::updating(function () use (&$dies): void {
    $dies && throw new RuntimeException('the worker ends here');
});
$give = fn () => (new ReflectionMethod(Market\Worker::class, 'port'))->invoke(new Market\Worker($cut), $cut->steps()->first());
is('ended in between', 'the worker ends here', rescue($give, fn (Throwable $end): string => $end->getMessage(), false));
is('the port is still there', [$server->id, 'Bedrock'], [$port->fresh()->server_id, $port->fresh()->notes]);
$dies = false;
$give();
is('given back and written down', [null, true, 'Bedrock'], [$port->fresh()->server_id, $cut->steps()->first()->data['gone'], $cut->steps()->first()->data['note']]);
$cut->delete();

// Taken off where settings were there before: our lines go, and what somebody has changed since then stays.
$config = 'plugins/Geyser-Spigot/config.yml';
$cross->about = ['config' => ['path' => $config, 'was' => ['bedrock.port' => '    port: 19132', 'java.auth-type' => '    auth-type: online'], 'now' => ['bedrock.port' => 25570, 'java.auth-type' => 'floodgate']]] + $cross->about;
$node = new Node($server);
$node->write($config, "bedrock:\n  port: 25570\n  address: 0.0.0.0\njava:\n  auth-type: offline\n");
$off = array_values(array_filter($cross->stepsOff($node, [], false, false), fn (array $step): bool => $step['act'] === 'yaml'));
$cut = Change::begin($server, $admin, 'uncross', ['title' => 'Geyser', 'names' => ['Geyser']], $off);
is('our lines go, theirs stay', ['done', "bedrock:\n  port: 19132\n  address: 0.0.0.0\njava:\n  auth-type: offline\n"], [settled($admin, $server, ['id' => $cut->uuid])['status'], (new Node($server))->text($config)]);
(new ReflectionMethod(Market\Worker::class, 'yaml'))->invoke(new Market\Worker($cut), $cut->steps()->first()); // stopped before it was ticked off, so once more
is('and back', ['undone', "bedrock:\n  port: 25570\n  address: 0.0.0.0\njava:\n  auth-type: offline\n"], [settled($admin, $server, ask($admin, $server, 'POST', "/changes/{$cut->uuid}/undo")[1])['status'], (new Node($server))->text($config)]);

foreach ([...$people, $stranger] as $person) {
    Subuser::query()->where('user_id', $person->id)->delete();
    $person->delete();
}
app(DeletesServers::class)->withForce()->delete($server);
is('rows go with the server', 0, Change::query()->where('server_id', $server->id)->count());
finish();
