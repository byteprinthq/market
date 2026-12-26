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
$root = [['name' => $jar, 'file' => true] + $facts, ['name' => '.fabric', 'file' => false, 'directory' => true], ['name' => 'mods', 'file' => false, 'directory' => true]];
Http::fake(function ($request) use ($root) {
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
    if (str_contains($request->url(), 'list-directory')) {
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
echo $wrong ? "$wrong of $asked WRONG\n" : "$asked right\n";
exit($wrong ? 1 : 0);
