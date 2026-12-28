<?php

// Folders such as .fabric stay in a server after it went back to other software. What the server file is, Versions knows; the node is
// played by the test. Inside a panel with Versions: php running.php (nothing is written, no server is asked)
declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Market\Node;
use Market\Setup;
use Pterodactyl\Models\Server;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'Market\\')) {
        require dirname(__DIR__).'/php/'.str_replace('\\', '/', substr($class, 7)).'.php';
    }
}, prepend: true);
config(['cache.default' => 'array']);
if (! class_exists(Versions\Running::class)) {
    exit("Versions is not installed here\n");
}

$eggs = app(Versions\Eggs::class);
$server = Server::query()->with('egg')->get()->first(fn (Server $one): bool => $eggs->jar($one->startup, $one->egg, $one) !== null);
if ($server === null) { // none here starts from a file right now: one is told so, only in memory
    $server = Server::query()->with('egg')->firstOrFail();
    $server->startup = 'java -jar server.jar';
}
$jar = $eggs->jar($server->startup, $server->egg, $server);
$facts = ['size' => 1000, 'modified' => '2026-12-24T12:00:00Z'];
$key = 'versions:jar:'.hash('sha256', $server->uuid.$jar.$facts['size'].$facts['modified']);
$root = [['name' => $jar, 'file' => true] + $facts, ['name' => '.fabric', 'file' => false, 'directory' => true], ['name' => 'mods', 'file' => false, 'directory' => true], ['name' => 'crash-reports', 'file' => false, 'directory' => true]];
$uptime = 90;
Http::fake(function ($request) use ($root, &$uptime) {
    // Two things only players need: a mod, and a pack of pictures, which lies outside of mods.
    $sums = ['V' => str_repeat('a', 40), 'P' => str_repeat('c', 40)];
    if (str_ends_with($request->url(), '/version_files')) {
        return Http::response(array_combine($sums, array_map(fn (string $one): array => ['id' => "v$one", 'project_id' => $one], array_keys($sums))));
    }
    if (str_contains($request->url(), 'modrinth.com/v2/projects')) {
        return Http::response(array_map(fn (string $one): array => ['id' => $one, 'slug' => $one, 'title' => $one, 'server_side' => 'unsupported'], array_keys($sums)));
    }
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
    if (preg_match('~/api/servers/[0-9a-f-]+$~', $request->url())) {
        return Http::response(['state' => 'starting', 'utilization' => ['uptime' => $uptime * 1000]]);
    }
    if (str_contains($request->url(), '/power')) {
        return Http::response(null, 204);
    }
    if (str_contains($request->url(), 'list-directory')) {
        if (trim($query['directory'] ?? '', '/') === 'crash-reports') {
            return Http::response(json_encode(array_map(fn (int $one): array => ['name' => "crash-$one.txt", 'file' => true] + ['size' => 1, 'modified' => '2026-12-24T12:00:00Z'], range(1, 2))));
        }

        return Http::response(json_encode(trim($query['directory'] ?? '', '/') === '' ? $root : []));
    }

    return Http::response(['error' => 'no'], 500);
});

$wrong = $asked = 0;
foreach (['vanilla' => 'Vanilla', 'paper' => 'Paper', 'fabric' => 'Fabric'] as $software => $name) {
    Cache::put($key, ['software' => $software, 'name' => $name, 'version' => '26.4.1', 'build' => null, 'sha' => 'x'], 60);
    $found = Setup::look($server, new Node($server));
    $asked++;
    if ([$found['software'], $found['game']] !== [$software, '26.4.1']) {
        $wrong++;
        echo "WRONG a server file of $name beside a folder .fabric: ", json_encode($found), "\n";
    }
}
// Right after a change Versions still reads the new file. What it has just put there counts, not the notes of the old software.
Cache::forget($key);
Illuminate\Support\Facades\Bus::fake();
Illuminate\Support\Facades\DB::beginTransaction();
foreach ([[1, 'quilt'], [60, 'fabric']] as [$minutes, $want]) { // an hour later the folder .fabric speaks again
    Versions\Change::query()->where('server_id', $server->id)->delete();
    Versions\Change::query()->create(['server_id' => $server->id, 'user_id' => 1, 'user_name' => 'x', 'kind' => 'change', 'status' => 'done', 'steps' => ['swap'], 'step' => 'swap', 'from' => [], 'to' => ['software' => 'quilt', 'version' => '1.20.1'], 'finished_at' => now()->subMinutes($minutes)]);
    $found = Setup::look($server, new Node($server));
    $asked++;
    if ($found['software'] !== $want) {
        $wrong++;
        echo "WRONG $minutes minutes after a change to Quilt: ", json_encode($found), "\n";
    }
}
Illuminate\Support\Facades\DB::rollBack();

// Such a pack was gone through again and again, until the queue had no memory left. The mod goes, the pictures stay, and it ends.
ini_set('memory_limit', '256M');
$path = (string) tempnam(sys_get_temp_dir(), 'pack');
$zip = new ZipArchive;
$zip->open($path, ZipArchive::OVERWRITE);
$file = fn (string $path, string $sum): array => ['path' => $path, 'hashes' => ['sha1' => str_repeat($sum, 40), 'sha512' => str_repeat('b', 128)], 'downloads' => ['https://cdn.modrinth.com/data/A/versions/B/a.jar'], 'fileSize' => 5];
$zip->addFromString('modrinth.index.json', (string) json_encode(['formatVersion' => 1, 'game' => 'minecraft', 'versionId' => '1', 'name' => 'T', 'dependencies' => ['minecraft' => '1.20.1', 'fabric-loader' => '0.16.0'],
    'files' => [$file('mods/view.jar', 'a'), $file('resourcepacks/pictures.zip', 'c')]]));
$zip->close();
$change = (new Market\Change)->forceFill(['about' => ['project' => 'T', 'source' => 'modrinth']])->setRelation('server', $server);
$review = Market\Pack::open($path)->review($change, Setup::of($server, new Node($server)), new Node($server));
unlink($path);
$asked++;
if ([$review['players'], array_column($review['only'], 'name'), $review['files']] !== [[str_repeat('a', 40), str_repeat('c', 40)], ['V'], 1]) {
    $wrong++;
    echo 'WRONG a pack with pictures only players need: ', json_encode([$review['players'], array_column($review['only'], 'name'), $review['files']]), "\n";
}

// A server that wrote down its crash and hangs. Two reports lie there: with one before, this start fell; with two, it is only slow.
Illuminate\Support\Facades\DB::beginTransaction();
$change = Market\Change::query()->create(['uuid' => (string) Illuminate\Support\Str::uuid(), 'server_id' => $server->id, 'user_id' => 1, 'kind' => 'pack', 'status' => 'running', 'about' => []]);
foreach (['fell just now' => [1, null, false], 'fell a while ago' => [1, 90, 'crashed'], 'only slow' => [2, null, false], 'began before the update' => [null, null, false]] as $name => [$before, $ago, $want]) {
    $step = Market\Step::query()->create(['change_id' => $change->id, 'place' => 1, 'act' => 'start', 'path' => '', 'data' => ['sent' => time() - 100, 'seen' => true, 'up' => 80, 'ran' => false, 'fell' => $ago === null ? null : time() - $ago] + ($before === null ? [] : ['reports' => $before])]);
    try {
        $said = (new ReflectionMethod(Market\Worker::class, 'start'))->invoke(new Market\Worker($change), $step);
    } catch (Market\Trouble $trouble) {
        $said = $trouble->why;
    }
    $asked++;
    if ([$said, isset($step->refresh()->data['fell'])] !== [$want, $before === 1]) {
        $wrong++;
        echo "WRONG $name: ", json_encode([$said, $step->data]), "\n";
    }
}
Illuminate\Support\Facades\DB::rollBack();

// Asked to stop four minutes ago. The server here is up for 90 seconds: it was started after that, so it is asked anew and gets its time.
foreach (['started anew since' => [240, false], 'still the same run' => [80, false], 'never stops' => [200, 'stop', 300]] as $name => $case) {
    [$ago, $want] = $case;
    $uptime = $case[2] ?? 90;
    $change = (new Market\Change)->forceFill(['id' => 0, 'status' => 'undoing'])->setRelation('server', $server);
    Cache::put('market:stopping:0', [time() - $ago, false], 60);
    try {
        $said = (new ReflectionMethod(Market\Worker::class, 'offline'))->invoke(new Market\Worker($change));
    } catch (Market\Trouble $trouble) {
        $said = $trouble->why;
    }
    $anew = time() - (Cache::get('market:stopping:0')[0] ?? 0) < 10;
    $asked++;
    if ([$said, $anew] !== [$want, $name === 'started anew since']) {
        $wrong++;
        echo "WRONG $name: ", json_encode([$said, $anew]), "\n";
    }
}
echo $wrong ? "$wrong of $asked WRONG\n" : "$asked right\n";
exit($wrong ? 1 : 0);
