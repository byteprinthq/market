<?php

// Add-ons on a server that looks like a Bedrock Dedicated Server: sent, read, installed, switched, removed and taken back, and what must not get in.
// Real files on the node and the panel's own queue; nothing is downloaded or started: php addons.php
use Illuminate\Support\Facades\{Cache, Queue};
use Market\{Change, Names, Node, Setup};
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Models\User;

require __DIR__.'/ask.php';
$admin = User::query()->where('root_admin', true)->orderBy('id')->first();
$server = own('Market bedrock');
$away = function () use (&$server): void {
    $server === null || app(DeletesServers::class)->withForce()->delete($server);
    $server = null;
};
register_shutdown_function($away);
// What a Node has seen it does not ask for again, and here the queue changes the files.
$node = fn (): Node => new Node($server);
$do = fn (string $method, string $path, array $data = []): array => ask($admin, $server, $method, $path, $data);
$level = (string) base64_decode((string) file_get_contents(__DIR__.'/level.b64'));
foreach (['bedrock_server' => 'program', 'server.properties' => "level-name=Bedrock level\n", 'worlds/Bedrock level/level.dat' => $level, 'worlds/Bedrock level/levelname.txt' => 'Bedrock level', 'behavior_packs/vanilla/manifest.json' => '{"header":{"name":"vanilla","uuid":"fe9f8597-5454-481a-8730-8d070a8e2e58","version":[1,0,0]},"modules":[{"type":"data"}]}'] as $path => $text) {
    $node()->write($path, $text);
}
Setup::choose($server, 'bedrock', '1.26.10.4');

$id = fn (string $name): string => sprintf('%s-%s-4%s-8%s-%s', ...sscanf(md5($name), '%8s%4s%3s%3s%12s'));
$manifest = fn (string $name, string $type, array $version, array $needs = []): string => (string) json_encode(['format_version' => 2, 'header' => ['name' => $name, 'description' => 'x', 'uuid' => $id($name), 'version' => $version, 'min_engine_version' => [1, 21, 0]],
    'modules' => [['type' => $type, 'uuid' => $id("$name module"), 'version' => $version]], 'dependencies' => array_map(fn (string $one): array => ['uuid' => $id($one), 'version' => $version], $needs)]);
$zip = function (array $all): string {
    $path = tempnam('/tmp', 'mka');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($all as $name => $text) {
        $zip->addFromString((string) $name, $text);
    }
    $zip->close();
    $data = (string) file_get_contents($path);
    unlink($path);

    return $data;
};
$send = function (string $name, string $data) use ($do, $node): array {
    [$code, $said] = $do('POST', '/addons/upload');
    if ($code !== 200) {
        return [$code, $said];
    }
    $node()->write("{$said['folder']}/$name", $data);

    return $do('POST', '/addons', ['folder' => $said['folder'], 'file' => $name]);
};
$read = function (string $name, string $data) use ($send, $admin, $server): array {
    [$code, $said] = $send($name, $data);

    return $code === 202 ? settled($admin, $server, $said, 60) : ['status' => "refused $code", 'said' => $said];
};
$files = function (string $folder = '') use (&$files, $node): array {
    $all = [];
    foreach ($node()->folder($folder) as $one) {
        $path = ltrim("$folder/{$one['name']}", '/');
        if ($path !== Node::HOME) {
            $all += $one['folder'] ? $files($path) : [$path => sha1((string) $node()->text($path))];
        }
    }
    ksort($all);

    return $all;
};

[$code, $page] = $do('GET', '/addons');
is('the page', [200, ['Bedrock level'], []], [$code, $page['worlds'] ?? null, array_column($page['packs'] ?? [], 'name')]);
$before = $files();

// What must not get in.
[, $sent] = $do('POST', '/addons/upload');
$node()->write("{$sent['folder']}/a.mcpack", 'x');
is('no way out of the folder', 422, $do('POST', '/addons', ['folder' => $sent['folder'], 'file' => '../../server.properties'])[0]);
is('no other ending', 422, $do('POST', '/addons', ['folder' => $sent['folder'], 'file' => 'a.exe'])[0]);
is('no other folder', 422, $do('POST', '/addons', ['folder' => '.market', 'file' => 'a.mcpack'])[0]);
is('no folder that nobody was given', 409, $do('POST', '/addons', ['folder' => '.market/in-0123456789abcdef', 'file' => 'a.mcpack'])[0]);
[, $sent] = $do('POST', '/addons/upload');
Cache::put("market:sent:$server->id:{$sent['folder']}", 999999, 60);
$node()->write("{$sent['folder']}/a.mcpack", 'x');
is('nor the one of somebody else', 409, $do('POST', '/addons', ['folder' => $sent['folder'], 'file' => 'a.mcpack'])[0]);
$hostile = ['no archive' => 'this is no archive', 'without a manifest' => $zip(['readme.txt' => 'x']), 'manifest is no json' => $zip(['manifest.json' => '{']), 'a path upwards' => $zip(['manifest.json' => $manifest('Evil', 'data', [1, 0, 0]), '../../evil.txt' => 'x']),
    'a pack of another kind' => $zip(['manifest.json' => $manifest('Skins', 'skin_pack', [1, 0, 0])]), 'more packs than anybody needs' => $zip(array_merge(...array_map(fn (int $n): array => ["p$n/manifest.json" => $manifest("P$n", 'data', [1, 0, 0])], range(1, 60))))];
foreach ($hostile as $name => $data) {
    $now = $read('bad.mcpack', $data);
    $packs = array_filter($now['about']['review']['packs'] ?? [], fn (array $one): bool => $one['fits']);
    is("refused: $name", true, $now['status'] === 'failed' || $packs === []);
    is("and nothing changed: $name", $before, $files());
}

// In, on, off, out, and back.
$both = $zip(['Lamp BP/manifest.json' => $manifest('Lamp', 'data', [1, 0, 0], ['Lamp looks']), 'Lamp BP/functions/a.mcfunction' => 'say 1', 'Lamp RP/manifest.json' => $manifest('Lamp looks', 'resources', [1, 0, 0])]);
$now = $read('lamp.mcaddon', $both);
is('read', ['review', ['Lamp', 'Lamp looks'], [true, true]], [$now['status'], array_column($now['about']['review']['packs'] ?? [], 'name'), array_column($now['about']['review']['packs'] ?? [], 'fits')]);
is('not a world that is not there', 404, $do('POST', "/addons/{$now['id']}", ['packs' => array_column($now['about']['review']['packs'], 'key'), 'world' => '../x', 'beta' => false, 'start' => false])[0]);
is('not a pack that is not in it', 422, $do('POST', "/addons/{$now['id']}", ['packs' => ['0123456789ab'], 'world' => null, 'beta' => false, 'start' => false])[0]);
// Something else begins at this very moment: it holds the lock, and the yes does not go past it.
$other = Cache::lock("market:begin:{$server->id}", 20);
$other->get();
[$code, $said] = $do('POST', "/addons/{$now['id']}", ['packs' => array_column($now['about']['review']['packs'], 'key'), 'world' => 'Bedrock level', 'beta' => false, 'start' => false]);
is('a yes waits for its turn', [409, 'working', 'review'], [$code, $said['trouble'] ?? null, Change::query()->where('uuid', $now['id'])->value('status')]);
$other->release();
[$code, $said] = $do('POST', "/addons/{$now['id']}", ['packs' => array_column($now['about']['review']['packs'], 'key'), 'world' => 'Bedrock level', 'beta' => false, 'start' => false]);
$in = $code === 202 ? settled($admin, $server, $said) : $said;
is('installed', 'done', $in['status'] ?? $in);
is('a second yes does nothing', 409, $do('POST', "/addons/{$now['id']}", ['packs' => array_column($now['about']['review']['packs'], 'key'), 'world' => null, 'beta' => false, 'start' => false])[0]);
[, $page] = $do('GET', '/addons');
is('listed with their versions', ['Lamp 1.0.0', 'Lamp looks 1.0.0'], array_values(array_map(fn (array $one): string => "{$one['name']} {$one['version']}", $page['packs'])));
$stack = fn (string $type): array => array_column(json_decode($node()->text("worlds/Bedrock level/world_{$type}_packs.json") ?? '[]', true) ?? [], 'pack_id');
is('and on in the world', [[$id('Lamp')], [$id('Lamp looks')]], [$stack('behavior'), $stack('resource')]);
$with = $files();
[$code, $said] = $do('PUT', '/addons', ['world' => 'Bedrock level', 'behavior' => [], 'resource' => [$id('Lamp looks')], 'required' => true, 'beta' => true, 'start' => false]);
is('switched', 'done', $code === 202 ? settled($admin, $server, $said)['status'] : $said);
is('off in the world, still on the server', [[], 1], [$stack('behavior'), preg_match('/^texturepack-required=true$/m', $node()->text('server.properties'))]);
is('not a pack nobody has', 404, $do('PUT', '/addons', ['world' => 'Bedrock level', 'behavior' => [$id('Nobody')], 'resource' => [], 'required' => false, 'beta' => false, 'start' => false])[0]);
$back = $do('POST', "/changes/{$said['id']}/undo");
is('taken back', ['undone', $with], [settled($admin, $server, $back[1])['status'], $files()]);
is('Mojang\'s own packs cannot be removed', 404, $do('POST', '/addons/remove', ['paths' => ['behavior_packs/vanilla']])[0]);
is('nor anything else', 404, $do('POST', '/addons/remove', ['paths' => ['worlds']])[0]);
[$code, $said] = $do('POST', '/addons/remove', ['paths' => array_column($page['packs'], 'path')]);
is('removed', 'done', $code === 202 ? settled($admin, $server, $said)['status'] : $said);
[, $page] = $do('GET', '/addons');
is('gone from the list and the world', [[], [], []], [$page['packs'], $stack('behavior'), $stack('resource')]);
is('and back', ['undone', $with], [settled($admin, $server, $do('POST', "/changes/{$said['id']}/undo")[1])['status'], $files()]);
is('the first one too: exactly as before', ['undone', $before], [settled($admin, $server, $do('POST', "/changes/{$in['id']}/undo")[1])['status'], $files()]);
// What a list says besides ids and versions stays, and a list nobody can read is not replaced.
$now = $read('lamp.mcaddon', $both);
$in = settled($admin, $server, $do('POST', "/addons/{$now['id']}", ['packs' => array_column($now['about']['review']['packs'], 'key'), 'world' => 'Bedrock level', 'beta' => false, 'start' => false])[1]);
$list = 'worlds/Bedrock level/world_resource_packs.json';
$mine = [['pack_id' => $id('Lamp looks'), 'subpack' => 'high', 'version' => [1, 0, 0]], ['pack_id' => strtoupper($id('Elsewhere')), 'subpack' => 'low', 'version' => [1, 0]]];
$node()->write($list, (string) json_encode($mine));
$set = fn (array $resource): array => $do('PUT', '/addons', ['world' => 'Bedrock level', 'behavior' => [$id('Lamp')], 'resource' => $resource, 'required' => false, 'beta' => false, 'start' => false]);
is('nothing else is nothing to do', 422, $set([$id('Lamp looks'), $id('Elsewhere')])[0]);
is('another order', 'done', settled($admin, $server, $set([$id('Elsewhere'), $id('Lamp looks')])[1])['status']);
is('and every word of both', array_reverse($mine), json_decode((string) $node()->text($list), true));
$node()->write($list, $odd = '[{"pack_id": "'.$id('Lamp looks').'", "version": [1, 0, 0]} {]');
[$code, $said] = $set([$id('Lamp looks')]);
is('a list nobody can read stays', [422, 'addon_list', $odd], [$code, $said['trouble'] ?? null, $node()->text($list)]);
$node()->delete($list);

// The same pack in two versions: one of them can be chosen, not both.
$now = $read('two.mcaddon', $zip(['old/manifest.json' => $manifest('Lamp', 'data', [1, 0, 0]), 'new/manifest.json' => $manifest('Lamp', 'data', [2, 0, 0]), 'rp/manifest.json' => $manifest('Lamp', 'resources', [1, 0, 0])]));
$keys = array_column($now['about']['review']['packs'] ?? [], 'key', 'version');
$all = array_column($now['about']['review']['packs'] ?? [], 'key');
$yes = fn (array $packs): array => $do('POST', "/addons/{$now['id']}", ['packs' => $packs, 'world' => null, 'beta' => false, 'start' => false]);
[$code, $said] = $yes($all);
is('not both', [3, 422, 'addon_same'], [count($all), $code, $said['trouble'] ?? null]);
[$code, $said] = $yes([$keys['2.0.0']]);
is('one of them', 'done', $code === 202 ? settled($admin, $server, $said)['status'] : $said);
$away();
finish();
