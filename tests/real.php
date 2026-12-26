<?php

// Really installs small open source projects from the sources into the files of a server of its own. The game itself is never started.
// Needs the network: php real.php [keep]
use Illuminate\Support\Facades\Http;
use Market\{Change, Known, Node, Setup};
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Models\{Server, User};

require __DIR__.'/ask.php';
$admin = User::query()->where('root_admin', true)->first();
// One that a run left behind when it broke off has the files of that run: then "nothing to do" would be right.
if ($left = Server::query()->where('name', 'Market real')->where('description', 'Made by the tests of Market')->first()) {
    app(DeletesServers::class)->delete($left);
}
$server = own('Market real');
// Looks anew every time: a Node remembers the folders it has seen.
$node = new class($server)
{
    public function __construct(private $server) {}

    public function __call(string $what, array $with): mixed
    {
        return (new Node($this->server))->$what(...$with);
    }
};
$do = fn (string $method, string $path, array $data = []): array => ask($admin, $server, $method, $path, $data);
$sha1 = function (string $path) use ($node): ?string {
    if ($node->stat($path) === null) {
        return null;
    }
    $temp = tempnam(sys_get_temp_dir(), 'real');
    $sums = $node->fetch($path, $temp, 200 * 1048576);
    unlink($temp);

    return $sums['sha1'];
};
$install = function (array $items, array $agreed = []) use ($do, $admin, $server): array {
    [$code, $plan] = $do('POST', '/plan', ['items' => $items]);
    is('planned', 200, $code);
    [$code, $said] = $do('POST', '/install', ['items' => $items, 'key' => $plan['key'], 'agreed' => $agreed]);
    is('started', 202, $code);

    return [$plan, $code === 202 ? settled($admin, $server, $said) : $said];
};
$installed = fn (): array => array_column($do('GET', '/installed')[1]['files'], null, 'path');

// A server that ran Paper 1.21.4 once
$node->write('version_history.json', '{"oldVersion":"","currentVersion":"1.21.4-232-12d8fe0 (MC: 1.21.4)"}');
Setup::forget($server);
$setup = $do('GET', '/')[1]['setup'];
is('recognised', ['paper', '1.21.4', ['history']], [$setup['software'], $setup['game'], $setup['why']]);

// With what it needs: ViaBackwards needs ViaVersion
$item = fn (string $source, string $project, ?string $version = null, string $type = 'plugin'): array => ['source' => $source, 'project' => $project, 'version' => $version, 'type' => $type];
[$plan, $change] = $install([$item('modrinth', 'NpvuJQoq')]);
is('two of them', ['ViaBackwards', 'ViaVersion'], array_column($plan['items'], 'title'));
is('needed by', ['ViaBackwards'], array_values(array_filter(array_column($plan['items'], 'for'))));
is('done', 'done', $change['status']);
$here = $installed();
foreach ($plan['items'] as $one) {
    is("{$one['title']} is there", true, isset($here[$one['path']]) && $here[$one['path']]['origin']['number'] === $one['number']);
    $file = Http::get("https://api.modrinth.com/v2/version/{$one['version']}")->json('files.0');
    is("{$one['title']} sum", $file['hashes']['sha1'], $sha1($one['path']));
}
is('nothing left over', [], array_keys($node->folder('.market')));

// An older version, and its update
[, $versions] = $do('GET', '/versions', ['source' => 'modrinth', 'type' => 'plugin', 'id' => 'fALzjamp', 'fitting' => 1]);
$old = $versions['versions'][1];
[$plan, $change] = $install([$item('modrinth', 'fALzjamp', $old['id'])]);
is('older one', ['done', $old['number']], [$change['status'], $plan['items'][0]['number']]);
$path = $plan['items'][0]['path'];
$before = $sha1($path);
is('update seen', $versions['versions'][0]['number'], $do('GET', '/updates', ['again' => 1])[1]['updates'][$path]['number'] ?? null);
is('read by the sums alone', 0, (function () use ($do, $server) {
    Known::query()->where('server_id', $server->id)->delete();
    for ($i = 0; $i < 5 && ($left = $do('POST', '/identify')[1]['unread']) > 0; $i++);

    return $left;
})());
is('known again', 'modrinth', $installed()[$path]['origin']['source'] ?? null);
[$plan, $update] = $install([$item('modrinth', 'fALzjamp')]);
is('updated', ['done', 'update', $old['number']], [$update['status'], $plan['items'][0]['does'], $plan['items'][0]['was']]);
$new = $plan['items'][0]['path'];
is('only the new one', [false, true], [$new !== $path && $node->stat($path) !== null, $node->stat($new) !== null]);
is('same again', 422, $do('POST', '/install', ['items' => [$item('modrinth', 'fALzjamp')], 'key' => $do('POST', '/plan', ['items' => [$item('modrinth', 'fALzjamp')]])[1]['key']])[0]);
[$plan, $older] = $install([$item('modrinth', 'fALzjamp', $old['id'])]);
is('going back says so', [true, true, 'done'], [$plan['items'][0]['older'], $older['about']['older'] ?? null, $older['status']]);
is('the update waits for it', ['later', 'Chunky'], array_values($do('GET', "/changes/{$update['id']}")[1]['stuck'] ?? []));
settled($admin, $server, $do('POST', "/changes/{$older['id']}/undo")[1]);
$undone = settled($admin, $server, $do('POST', "/changes/{$update['id']}/undo")[1]);
is('update taken back', ['undone', $before], [$undone['status'], $sha1($path)]);

// Off, on, away, back
$off = settled($admin, $server, $do('POST', '/switch', ['path' => $path, 'on' => false])[1]);
is('off', [true, true], [$installed()["$path.disabled"]['off'] ?? false, isset($installed()["$path.disabled"]['origin'])]);
$on = settled($admin, $server, $do('POST', '/switch', ['path' => "$path.disabled", 'on' => true])[1]);
is('on', false, $installed()[$path]['off'] ?? null);
$gone = settled($admin, $server, $do('POST', '/remove', ['paths' => [$path]])[1]);
is('removed', ['done', null], [$gone['status'], $node->stat($path)]);
is('an earlier change waits for the later one', 409, $do('POST', "/changes/{$on['id']}/undo")[0]);
$back = settled($admin, $server, $do('POST', "/changes/{$gone['id']}/undo")[1]);
is('back with its origin', ['undone', $before, 'Chunky'], [$back['status'], $sha1($path), $installed()[$path]['origin']['title'] ?? null]);

// Never over a file of somebody else
settled($admin, $server, $do('POST', '/remove', ['paths' => [$path]])[1]);
$node->write($path, 'mine');
[, $plan] = $do('POST', '/plan', ['items' => [$item('modrinth', 'fALzjamp', $old['id'])]]);
is('says it is there', basename($path), $plan['items'][0]['there'] === null ? null : basename($plan['items'][0]['there']));
is('refused', 409, $do('POST', '/install', ['items' => [$item('modrinth', 'fALzjamp', $old['id'])], 'key' => $plan['key']])[0]);
is('untouched', 'mine', $node->text($path));
[, $over] = $install([$item('modrinth', 'fALzjamp', $old['id'])], [$plan['items'][0]['there']]);
is('replaced when agreed', ['done', $before], [$over['status'], $sha1($path)]);
settled($admin, $server, $do('POST', "/changes/{$over['id']}/undo")[1]);
is('mine is back', 'mine', $node->text($path));
$node->delete($path);

// Hangar and SpigotMC
[, $hits] = $do('GET', '/search', ['source' => 'hangar', 'type' => 'plugin', 'q' => 'maintenance']);
$hit = array_find($hits['hits'], fn (array $hit): bool => ! $hit['away'] && $hit['title'] === 'Maintenance');
[$plan, $change] = $install([$item('hangar', $hit['id'])]);
is('hangar describes it', true, count($do('GET', '/project', ['source' => 'hangar', 'type' => 'plugin', 'id' => $hit['id']])[1]['body']) > 0);
is('hangar', ['done', true], [$change['status'], $plan['items'][0]['checked']]);
[$plan, $change] = $install([$item('spiget', '28140')]);
is('spigot', ['done', false], [$change['status'], $plan['items'][0]['checked']]);
is('a paid or outside one is a link', true, in_array('away', array_column($do('POST', '/plan', ['items' => [$item('spiget', '2124')]])[1]['remarks'] ?? [], 'code'), true));

// Data pack and resource pack
[, $hits] = $do('GET', '/search', ['source' => 'modrinth', 'type' => 'datapack', 'q' => '', 'sort' => 'downloads']);
[$plan, $change] = $install([$item('modrinth', $hits['hits'][0]['id'], null, 'datapack')]);
is('data pack', ['done', true], [$change['status'], str_starts_with($plan['items'][0]['path'], 'world/datapacks/')]);
$properties = $node->text('server.properties') ?? '';
[, $hits] = $do('GET', '/search', ['source' => 'modrinth', 'type' => 'resourcepack', 'q' => '', 'sort' => 'downloads']);
[$plan, $pack] = $install([$item('modrinth', $hits['hits'][0]['id'], null, 'resourcepack')]);
is('resource pack', ['done', true], [$pack['status'], str_contains($node->text('server.properties'), 'resource-pack=https://cdn.modrinth.com/')]);
is('and named', $hits['hits'][0]['title'], $do('GET', '/installed')[1]['resourcepack']['title'] ?? null);
settled($admin, $server, $do('POST', "/changes/{$pack['id']}/undo")[1]);
is('properties as before', trim(preg_replace('/^resource-pack[\w-]*=\R?/m', '', $properties)), trim(preg_replace('/^resource-pack[\w-]*=\R?/m', '', $node->text('server.properties'))));

// A modpack, on a server for Fabric
foreach (array_keys($node->folder('plugins')) as $name) {
    if (str_ends_with((string) $name, '.jar')) {
        $node->delete("plugins/$name");
    }
}
$node->delete('version_history.json');
$node->write('mods/mine.jar', 'mine');
$node->write('server.properties', "motd=Keep me\n");
Setup::choose($server, 'fabric', '1.21.4');
[$code, $reading] = $do('POST', '/packs', ['source' => 'modrinth', 'project' => 'sTicmJba', 'version' => 'boBwBVjw']);
is('pack asked', 202, $code);
$review = settled($admin, $server, $reading);
is('read', 'review', $review['status']);
echo json_encode($review['about']['review'] ?? $review, 320)."\n";
is('nothing changed yet', ['mine.jar'], array_keys($node->folder('mods')));
[$code, $plan] = $do('GET', "/packs/{$review['id']}");
is('it fits, but the memory is tight', [200, false, true], [$code, $plan['change'], $plan['memory']['tight']]);
is('nobody is made to run a pack without memory in silence', [409, 'tight'], (fn (array $said): array => [$said[0], $said[1]['trouble']])($do('POST', "/packs/{$review['id']}", ['aside' => true, 'backup' => true])));
[$code, $said] = $do('POST', "/packs/{$review['id']}", ['aside' => true, 'backup' => true, 'tight' => true]);
is('agreed', 202, $code);

// Interrupted in the middle: the job is lost, the next one goes on
$half = settled($admin, $server, $said, 4);
$seen = $half['done'];
$done = settled($admin, $server, $said, 400);
is('pack done', 'done', $done['status']);
echo "steps {$done['total']}, seen on the way $seen\n";
is('mine is aside', null, $node->stat('mods/mine.jar'));
is('properties kept', "motd=Keep me\n", $node->text('server.properties'));
$wrong = 0;
$puts = Change::query()->where('uuid', $done['id'])->first()->steps()->where('act', 'put')->get();
foreach ($puts as $step) {
    $wrong += $sha1($step->path) === $step->data['sums']['sha1'] ? 0 : 1;
}
is('every sum of '.count($puts), 0, $wrong);
is('a backup was made', 1, $server->backups()->whereNotNull('completed_at')->where('is_successful', true)->count());
$undo = settled($admin, $server, $do('POST', "/changes/{$done['id']}/undo")[1], 300);
is('pack taken back', ['undone', 'mine', ['mine.jar']], [$undo['status'], $node->text('mods/mine.jar'), array_keys($node->folder('mods'))]);

if (($argv[1] ?? '') !== 'keep') {
    foreach ($server->backups as $backup) {
        app(Pterodactyl\Contracts\Backups\DeletesBackups::class)->delete($backup);
    }
    app(DeletesServers::class)->withForce()->delete($server);
}
finish();
