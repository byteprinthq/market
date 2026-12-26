<?php

// Every route, asked by an administrator, by people with some rights, by a stranger and by nobody, and with wrong input.
// Needs a panel with Market and a node that answers: php routes.php. Makes a server of its own and deletes it again.
use Market\{Change, Node, Setup};
use Pterodactyl\Models\{Subuser, User};
use Pterodactyl\Contracts\Servers\DeletesServers;

require __DIR__.'/ask.php';
$admin = User::query()->where('root_admin', true)->first();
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
    'installer' => ['ext.market.view', 'ext.market.install', 'file.read', 'file.create', 'file.update'], 'manager' => ['ext.market.view', 'ext.market.manage', 'file.read', 'file.update', 'file.delete']];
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
    ['packs', 'POST', '/packs', ['source' => 'modrinth', 'project' => 'x'], 422], ['packs', 'POST', "/packs/$id", ['aside' => true, 'backup' => false], 404], ['packs', 'DELETE', "/packs/$id", [], 404],
    ['packs', 'GET', "/packs/$id", [], 404], ['packs', 'GET', '/pack', [], 404], ['packs', 'POST', '/pack/out', ['software' => false, 'backup' => false], 404], ['view', 'GET', '/worlds'], ['view', 'GET', '/inside', ['source' => 'modrinth', 'type' => 'modpack', 'id' => '1KVo5zza', 'version' => 'x'], 422],
    ['view', 'GET', '/kept'], ['packs', 'DELETE', '/kept', ['name' => 'plugins_before_1'], 404], ['view', 'POST', "/changes/$id/undo", [], 404], ['view', 'POST', "/changes/$id/on", [], 404],
];
$may = ['none' => [], 'files' => [], 'look' => ['view'], 'half' => ['view'], 'installer' => ['view', 'read', 'install'], 'manager' => ['view', 'read', 'manage']];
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
is('switched off', ['done', true], [$off['status'], $node->stat('plugins/mine.jar.disabled') !== null]);
is('an installer may not take it back', 403, ask($people['installer'], $server, 'POST', "/changes/{$off['id']}/undo")[0]);
$other = Pterodactyl\Models\Server::query()->where('name', 'Survival')->first();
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

foreach ([...$people, $stranger] as $person) {
    Subuser::query()->where('user_id', $person->id)->delete();
    $person->delete();
}
app(DeletesServers::class)->withForce()->delete($server);
is('rows go with the server', 0, Change::query()->where('server_id', $server->id)->count());
finish();
