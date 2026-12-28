<?php

// Everything comes to an end: packs and mods that need themselves or each other, name a file twice, bring nothing, or hold what nobody expects,
// and a change whose worker died. The node and Modrinth are played by the test, what it writes is rolled back. Inside a panel: php ends.php
declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Market\Change;
use Market\ChangeJob;
use Market\Node;
use Market\Pack;
use Market\Planner;
use Market\Setup;
use Market\Shelf;
use Market\Worker;
use Pterodactyl\Models\Server;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'Market\\')) {
        require dirname(__DIR__).'/php/'.str_replace('\\', '/', substr($class, 7)).'.php';
    }
}, prepend: true);
config(['cache.default' => 'array', 'cache.limiter' => 'array']); // the questions here do not count towards those of the panel
$app->forgetInstance(Illuminate\Cache\RateLimiter::class);
Illuminate\Support\Facades\RateLimiter::clearResolvedInstances();
ini_set('memory_limit', '128M'); // what a worker of the panel has: whatever runs in a circle dies here, and the part has no result
set_time_limit(80);

$asked = $wrong = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: ", mb_substr((string) json_encode($got), 0, 400), ' and not ', mb_substr((string) json_encode($want), 0, 400), "\n";
    }
};

/** @var array<string, array{sum: string, side: string, needs: list<string>}> $world what Modrinth knows, by project */
$world = [];
$version = function (string $id) use (&$world): array {
    return ['id' => "v$id", 'project_id' => $id, 'version_number' => '1', 'version_type' => 'release', 'game_versions' => ['1.20.1'], 'loaders' => ['fabric'], 'date_published' => '2026-01-01T00:00:00Z',
    'files' => [['filename' => "$id.jar", 'size' => 5, 'url' => "https://cdn.modrinth.com/data/$id/versions/1/$id.jar", 'primary' => true, 'hashes' => ['sha1' => $world[$id]['sum'], 'sha512' => str_repeat('b', 128)]]],
    'dependencies' => array_map(fn (string $need): array => ['project_id' => $need, 'dependency_type' => 'required'], $world[$id]['needs'])];
};
$project = function (string $id) use (&$world): array {
    return ['id' => $id, 'slug' => $id, 'title' => $id, 'project_type' => 'mod', 'server_side' => $world[$id]['side'], 'loaders' => ['fabric'], 'game_versions' => ['1.20.1']];
};
Http::fake(function ($request) use (&$world, $version, $project) {
    [$url, $path] = [$request->url(), (string) parse_url($request->url(), PHP_URL_PATH)];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    if (str_contains($url, 'api.modrinth.com')) {
        return Http::response(match (true) {
            str_ends_with($path, '/version_files') => (function () use ($request, $world, $version): array {
                $by = array_flip(array_map(fn (array $one): string => $one['sum'], $world));
                $found = [];
                foreach ($request['hashes'] as $sum) {
                    isset($by[$sum]) && $found[$sum] = $version((string) $by[$sum]);
                }

                return $found;
            })(),
            str_ends_with($path, '/projects') => array_map($project, json_decode($query['ids'], true)),
            preg_match('~/version/v(\w+)$~', $path, $found) === 1 => $version($found[1]),
            preg_match('~/project/(\w+)/version$~', $path, $found) === 1 => [$version($found[1])],
            preg_match('~/project/(\w+)$~', $path, $found) === 1 => $project($found[1]),
            default => [],
        });
    }
    if (str_contains($path, 'list-directory')) {
        return Http::response('[]');
    }
    if (preg_match('~/api/servers/[0-9a-f-]+$~', $path) === 1) {
        return Http::response(['state' => 'offline', 'utilization' => ['uptime' => 0]]);
    }

    return Http::response(null, 204);
});

$server = Server::query()->with('egg', 'node')->firstOrFail();
$node = new Node($server);
$setup = Setup::settle(['software' => 'fabric', 'game' => '1.20.1', 'world' => 'world', 'why' => [], 'plugins' => '']);
$sum = fn (string $id): string => sha1($id);
$mod = fn (string $id, string $side, array $needs = []): array => [$id => ['sum' => $sum($id), 'side' => $side, 'needs' => $needs]];
$file = fn (string $id, string $path = '', array $more = []): array => $more + ['path' => $path ?: "mods/$id.jar", 'hashes' => ['sha1' => $sum($id), 'sha512' => str_repeat('b', 128)], 'downloads' => ['https://cdn.modrinth.com/data/A/versions/B/a.jar'], 'fileSize' => 5];
$make = function (array $files, int $extras = 0): string {
    $zip = new ZipArchive;
    $zip->open($path = (string) tempnam(sys_get_temp_dir(), 'pack'), ZipArchive::OVERWRITE);
    $zip->addFromString('modrinth.index.json', (string) json_encode(['formatVersion' => 1, 'game' => 'minecraft', 'versionId' => '1', 'name' => 'T', 'files' => $files, 'dependencies' => ['minecraft' => '1.20.1', 'fabric-loader' => '0.16.0']]));
    for ($at = 0; $at < $extras; $at++) {
        $zip->addFromString("overrides/config/some/folder/setting-$at.json", '{}');
    }
    $zip->close();

    return $path;
};
// Reads a pack as the worker does, twice: for the summary, and again without what only players need when the steps are planned.
$read = function (array $files, int $extras = 0) use ($make, $server, $node, $setup): array {
    $change = (new Change)->forceFill(['id' => 1, 'about' => ['project' => 'T', 'source' => 'modrinth', 'title' => 'T']])->setRelation('server', $server);
    Cache::flush(); // only this test's own
    $path = $make($files, $extras);
    try {
        $review = Pack::open($path)->review($change, $setup, $node);
        $steps = Pack::open($path)->without($review['players'])->steps($change, $setup, $node, ['aside' => true, 'backup' => false, 'start' => false, 'theirs' => false, 'want' => null, 'folders' => [], 'running' => false]);
    } finally {
        unlink($path);
    }
    $put = array_column(array_filter($steps, fn (array $step): bool => $step['act'] === 'put'), 'path');
    sort($put);

    return [$put, [...$review['skipped_names'], ...array_column($review['only'], 'name')], $review['files'], count($steps), array_column($review['contents'], 'title')];
};

$world = $mod('view', 'unsupported') + $mod('pictures', 'unsupported') + $mod('light', 'unsupported') + $mod('game', 'required');
$is('files outside of mods', [['mods/game.jar', 'resourcepacks/pictures.zip', 'shaderpacks/light.zip'], ['view'], 3, 5, ['game', 'light', 'pictures']],
    $read([$file('view'), $file('pictures', 'resourcepacks/pictures.zip'), $file('light', 'shaderpacks/light.zip'), $file('game')]));
$is('only files outside of mods', [['resourcepacks/pictures.zip'], [], 1, 3, ['pictures']], $read([$file('pictures', 'resourcepacks/pictures.zip')]));
$is('one file in and outside of mods', [['resourcepacks/view.jar'], ['view'], 1, 3, ['view']], $read([$file('view'), $file('view', 'resourcepacks/view.jar')]));

$world = $mod('self', 'required', ['self']) + $mod('alone', 'unsupported', ['alone']);
$is('mods that need themselves', [['mods/self.jar'], ['alone'], 1, 3, ['self']], $read([$file('self'), $file('alone')]));
$world = $mod('one', 'unsupported', ['two']) + $mod('two', 'unsupported', ['one']) + $mod('left', 'required', ['right']) + $mod('right', 'unsupported', ['left']);
$is('two that need each other', [['mods/left.jar', 'mods/right.jar'], ['one', 'two'], 2, 4, ['left', 'right']], $read([$file('one'), $file('two'), $file('left'), $file('right')]));
$world = $mod('a', 'required', ['b']) + $mod('b', 'unsupported', ['c']) + $mod('c', 'unsupported', ['a', 'gone', 'gone']);
$is('three in a ring, and one that is nowhere', [['mods/a.jar', 'mods/b.jar', 'mods/c.jar'], [], 3, 5, ['a', 'b', 'c']], $read([$file('a'), $file('b'), $file('c')]));

$world = $mod('game', 'required') + $mod('view', 'unsupported');
$is('a file listed twice', [['mods/GAME.jar'], [], 1, 3, ['game']], $read([$file('game'), $file('game'), $file('game', 'mods/GAME.jar')]));
$is('a file for players listed twice', [[], ['view'], 0, 2, []], $read([$file('view'), $file('view'), $file('view', 'mods/other.jar')]));
$is('one file under two names', [['mods/game.jar', 'mods/other.jar'], [], 2, 4, ['game']], $read([$file('game'), $file('game', 'mods/other.jar')]));
$is('CurseForge names a file twice', [['path' => 'mods/A.jar', 'n' => 2], ['path' => 'mods/b.jar', 'n' => 3]], Pack::once([['path' => 'mods/a.jar', 'n' => 1], ['path' => 'mods/A.jar', 'n' => 2], ['path' => 'mods/b.jar', 'n' => 3]]));
$is('an empty pack', [[], [], 0, 2, []], $read([]));
$is('only settings', [[], [], 0, 4, []], $read([], 2));

$world = [];
$odd = ['never heard of', '', null, 7, true, [], ['unsupported'], 'UNSUPPORTED'];
$files = array_map(fn (int $at): array => $file("e$at", more: ['env' => ['server' => $odd[$at], 'client' => $odd[$at]]]), array_keys($odd));
$files = [...$files, $file('e8', more: ['env' => 'server']), $file('e9', more: ['env' => null]), $file('no', more: ['env' => ['server' => 'unsupported']])];
$is('sides nobody has heard of', [10, ['no.jar'], 10], (fn (array $said): array => [count($said[0]), $said[1], $said[2]])($read($files)));

foreach (['modrinth.index.json', 'manifest.json'] as $list) {
    foreach (['[[]],' => 3_000_000, '1,' => 7_000_000] as $part => $times) {
        $zip = new ZipArchive;
        $zip->open($path = (string) tempnam(sys_get_temp_dir(), 'pack'), ZipArchive::OVERWRITE);
        $zip->addFromString($list, '{"formatVersion":1,"game":"minecraft","files":['.str_repeat($part, $times).'1]}');
        $zip->close();
        try {
            Pack::open($path);
            $said = 'opened';
        } catch (Market\Trouble $trouble) {
            $said = $trouble->why;
        }
        unlink($path);
        $is("$list full of $part", 'pack', $said);
    }
}

// Installing one mod asks for what it needs, and what that needs.
$world = $mod('self', 'required', ['self', 'self']) + $mod('left', 'required', ['right']) + $mod('right', 'required', ['left']) + $mod('a', 'required', ['b', 'c']) + $mod('b', 'required', ['c', 'a']) + $mod('c', 'required', ['a', 'b']);
for ($at = 0; $at < 60; $at++) {
    $world += $mod("d$at", 'required', ['d'.($at + 1)]);
}
$plan = function (string ...$ids) use ($server, $setup, $node): array {
    Cache::flush();
    try {
        return array_column((new Planner($server, $setup, $node, new Shelf($server, $setup, $node)))->plan(array_map(fn (string $id): array => ['source' => 'modrinth', 'project' => $id, 'type' => 'mod'], $ids))['items'], 'project');
    } catch (Market\Trouble $trouble) {
        return [$trouble->why];
    }
};
$is('install one that needs itself', ['self'], $plan('self'));
$is('install one of two that need each other', ['left', 'right'], $plan('left'));
$is('install a ring of three', ['a', 'b', 'c'], $plan('a'));
$is('install the same twice', ['self'], $plan('self', 'self'));
$is('install a chain without an end', ['many'], $plan('d0'));

Cache::flush();
// The largest pack that is allowed, every file known, with the memory of a worker.
config(['cache.default' => 'null']);
$world = [];
$files = [];
for ($at = 0; $at < 5000; $at++) {
    $world += $mod("m$at", $at % 2 ? 'required' : 'unsupported', ['m'.(($at + 1) % 5000)]); // each needs the next, the last one the first
    $files[] = $file("m$at");
}
$is('the largest pack', [5000, [], 5000, 15002], (fn (array $said): array => [count($said[0]), $said[1], $said[2], $said[3]])($read($files, 10000)));
$peak = intdiv(memory_get_peak_usage(true), 1048576);
$world = $files = [];
config(['cache.default' => 'array']);

// A worker that dies leaves its mark behind. Reading is not begun again, a step once more, and then the change waits for a person.
Bus::fake();
DB::beginTransaction();
foreach (['reading' => [1 => 'failed'], 'waiting' => [1 => 'done', 2 => 'failed'], 'undoing' => [1 => 'undone', 2 => 'failed']] as $status => $begun) {
    foreach ($begun as $times => $want) {
        $change = Change::query()->create(['uuid' => (string) Str::uuid(), 'server_id' => $server->id, 'user_id' => 1, 'kind' => 'remove', 'status' => $status, 'about' => ['title' => 'T']]);
        Change::query()->whereKey($change->id)->update(['updated_at' => now()->subHour()]);
        $is("$status, to be taken up", true, Change::stalled()->whereKey($change->id)->exists());
        Cache::put("market:tried:{$change->id}", $times, 600);
        (new ChangeJob($change->id))->handle();
        $is("$status, died $times times", $want, $change->refresh()->status);
        Change::query()->whereKey($change->id)->update(['updated_at' => now()->subHour()]);
        $is("$status, not taken up again", false, Change::stalled()->whereKey($change->id)->exists());
        $is("$status, a person may begin anew", null, Cache::get("market:tried:{$change->id}"));
    }
}
$is('nothing was queued again', 0, Bus::dispatched(ChangeJob::class)->count());
// A fault that a worker lives through is no death, however often it comes.
$change = Change::query()->create(['uuid' => (string) Str::uuid(), 'server_id' => $server->id, 'user_id' => 1, 'kind' => 'pack', 'status' => 'reading', 'about' => ['title' => 'T', 'source' => 'modrinth', 'pack' => ['url' => 'http://not.example/', 'sums' => []]]]);
(new ChangeJob($change->id))->handle();
$is('a fault', ['failed', 'address', null], [$change->refresh()->status, $change->trouble['why'], Cache::get("market:tried:{$change->id}")]);
DB::rollBack();
$is('one attempt for each job', 1, (new ChangeJob(0))->tries);

echo $wrong ? "$wrong of $asked WRONG\n" : "$asked asked, 0 wrong, peak $peak MB\n";
exit($wrong ? 1 : 0);
