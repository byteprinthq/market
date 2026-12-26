<?php

// A real modpack whose worker is killed again and again in the middle of its work, and has to end as if nothing had happened.
// Needs the network: php broken.php
use Illuminate\Support\Facades\{Cache, Queue};
use Market\{Change, Node, Setup, Worker};
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Models\User;

if (($argv[1] ?? '') === 'work') {
    require __DIR__.'/ask.php';
    (new Worker(Change::query()->findOrFail((int) $argv[2])))->run();
    exit;
}
require __DIR__.'/ask.php';
$admin = User::query()->where('root_admin', true)->first();
$server = own('Market broken');
// Taken away however this ends: after an exception the handler of the panel ends the program, so finally alone is not enough.
$away = function () use (&$server): void {
    $server === null || app(DeletesServers::class)->withForce()->delete($server);
    $server = null;
};
register_shutdown_function($away);
$node = fn (): Node => new Node($server);
$do = fn (string $method, string $path, array $data = []): array => ask($admin, $server, $method, $path, $data);
Setup::choose($server, 'fabric', '26.3');
$node()->write('mods/mine.jar', 'mine');
$node()->write('server.properties', "motd=Keep me\n");
$node()->write('config/c2me.toml', 'before');

Queue::fake(); // from here on only the workers below do something
[, $said] = $do('POST', '/packs', ['source' => 'modrinth', 'project' => 'Y7ynFmRp', 'version' => 'LyCqRpt4']);
$change = Change::query()->where('uuid', $said['id'])->first();
(new Worker($change))->run();
$review = $change->refresh()->about['review'];
echo json_encode($review, 320)."\n";
is('read', ['review', ['server.properties'], ['config/c2me.toml'], 1], [$change->status, $review['left'], $review['replaces'], $review['others']]);
is('agreed', 202, $do('POST', "/packs/{$change->uuid}", ['aside' => true, 'backup' => false, 'tight' => true])[0]);

// One step may be begun twice. Killed there a second time the change stops and waits for a person, who presses "Go on". It must always be possible.
$kill = function (string $until) use ($change, $do): int {
    $stops = 0;
    for ($killed = 0; $change->refresh()->status !== $until && $killed < 400; $killed++) {
        $child = proc_open([PHP_BINARY, __FILE__, 'work', (string) $change->id], [], $pipes);
        usleep(random_int(350, 1100) * 1000);
        proc_terminate($child, 9);
        proc_close($child);
        Cache::lock("market:work:{$change->id}")->forceRelease(); // would run out by itself after 75 seconds
        if ($change->refresh()->status === 'failed') {
            if (($change->trouble['why'] ?? null) !== 'unknown' || $do('POST', "/changes/{$change->uuid}/on")[0] !== 202) {
                echo json_encode($change->trouble)."\n";
                break;
            }
            $stops++;
        }
    }
    echo "gone on by hand $stops times\n";

    return $killed;
};
echo 'killed '.$kill('done')." times\n";
is('done', 'done', $change->status);
$wrong = [];
foreach ($change->steps as $step) {
    $temp = tempnam(sys_get_temp_dir(), 'broken');
    if ($step->act === 'put' && $node()->fetch($step->path, $temp, 200 * 1048576)['sha1'] !== $step->data['sums']['sha1']) {
        $wrong[] = $step->path;
    }
    if ($step->act === 'entry' && $node()->stat($step->path)['size'] !== $step->data['size']) {
        $wrong[] = $step->path;
    }
    unlink($temp);
}
is('every file whole', [], $wrong);
is('all there', $review['files'], count(array_filter(array_keys($node()->folder('mods')), fn ($name): bool => str_ends_with((string) $name, '.jar'))));
is('kept', ["motd=Keep me\n", null], [$node()->text('server.properties'), $node()->stat('mods/mine.jar')]);
is('taking back', 202, $do('POST', "/changes/{$change->uuid}/undo")[0]);
echo 'killed '.$kill('undone')." times\n";
is('as before', [['mine.jar'], 'before', ['c2me.toml']], [array_keys($node()->folder('mods')), $node()->text('config/c2me.toml'), array_keys($node()->folder('config'))]);

$away();
finish();
