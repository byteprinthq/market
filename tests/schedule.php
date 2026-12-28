<?php
// What runs every minute costs one question while nothing waits, and still does its work when something does. Writes to a table in memory only.
// Run in a panel container, from a copy of this folder: timeout 120 php tests/schedule.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
spl_autoload_register(static fn (string $c) => str_starts_with($c, 'Market\\') && is_file($f = dirname(__DIR__).'/php/'.str_replace('\\', '/', substr($c, 7)).'.php') ? require $f : null);
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\{Bus, DB};

config(['database.connections.wire' => ['driver' => 'sqlite', 'database' => ':memory:'], 'database.default' => 'wire']);
$wrong = $asked = $queries = 0;
DB::listen(function () use (&$queries): void { $queries++; });
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$ask = function (Closure $what) use (&$queries): array {
    Bus::fake();
    $queries = 0;
    $said = $what();

    return [$said, $queries, count(Bus::dispatched(Market\ChangeJob::class))];
};
$then = fn (int $minutes): string => now()->subMinutes($minutes)->format('Y-m-d H:i:s');
DB::statement('create table market_changes (id integer primary key, server_id int, status text, about text, updated_at text)');
$row = fn (string $status, int $ago, array $about = []) => DB::table('market_changes')->insert(['server_id' => 1, 'status' => $status, 'about' => json_encode($about), 'updated_at' => $then($ago)]);
$revive = fn () => (new Market\ReviveCommand)->handle();

$row('done', 60);
$row('running', 1);
$is('nothing waits: the command is not started', false, Market\Change::waits());
$is('and asking is one question', 1, $ask(fn () => Market\Change::waits())[1]);
$row('running', 10);
$is('one that got lost, as after a restart: the command is started', true, Market\Change::waits());
$is('and the change is queued again', 1, $ask($revive)[2]);
// A summary of Market 1.0 has not what the page shows now: the page once broke on it. The pack is read once more instead.
DB::table('market_changes')->delete();
$row('review', 60, ['review' => ['game' => '1.21', 'contents' => []]]);
$is('a pack that waits for a decision is left alone', false, Market\Change::waits());
$row('review', 1, ['review' => ['game' => '1.21']]);
$old = Market\Change::query()->latest('id')->first();
$is('one that 1.0 has read is read again', [true, true, 1, 'reading'], [$old->outdated(), Market\Change::waits(), $ask($revive)[2], $old->refresh()->status]);
$is('the scheduler asks it', 1, preg_match("/command\\('market:revive'\\)->everyMinute\\(\\)->when\\(Change::waits/", (string) file_get_contents(dirname(__DIR__).'/php/MarketProvider.php')));
// "Restart the server" is only said when something came after the start.
$made = fn (int $ago, array $about = []): Market\Change => (new Market\Change)->forceFill(['about' => $about, 'updated_at' => now()->subSeconds($ago)]);
$is('restart: changed while it ran, changed before, off, started by the change itself', [true, false, false, false], [
    Market\ManageController::waits($made(10), ['running' => true, 'uptime' => 100]), Market\ManageController::waits($made(100), ['running' => true, 'uptime' => 10]),
    Market\ManageController::waits($made(10), ['running' => false, 'uptime' => 0]), Market\ManageController::waits($made(10, ['started' => time() - 60]), ['running' => true, 'uptime' => 55])]);
DB::statement('create table market_files (id integer primary key, server_id int, origin text)');
$is('no plugin of a source on any server: the daily look is not started', false, Market\LookCommand::wanted());
DB::statement('drop table market_files');
$is('nor without its table', false, Market\LookCommand::wanted());
$is('a look takes long: it never holds up the other jobs', 1, preg_match("/command\\('market:look'\\).*->when\\(LookCommand::wanted.*->runInBackground\\(\\)/", (string) file_get_contents(dirname(__DIR__).'/php/MarketProvider.php')));
DB::statement('drop table market_changes');
$is('without its table: nothing, and no fault', false, Market\Change::waits());

// The daily look for newer versions: not for a panel where nothing was installed and no crossplay is set up.
Pterodactyl\Facades\Extensions::swap(new class { public function settings(string $id): object { return new class { public function get(string $key, mixed $or = null): mixed { return $or; } }; } });
$is('without the tables: no look', false, Market\LookCommand::wanted());
DB::statement('create table market_files (id integer primary key, server_id int, origin text)');
DB::statement('create table market_crossplay (id integer primary key, server_id int)');
DB::table('market_files')->insert(['server_id' => 1, 'origin' => null]);
$is('nothing set up: no look', false, Market\LookCommand::wanted());
DB::table('market_crossplay')->insert(['server_id' => 1]);
$is('crossplay alone is enough', true, Market\LookCommand::wanted());

// The scheduler of an ordinary panel is root, its pages are not. A folder root makes, or one left behind closed, belongs to the owner of the storage.
if (posix_geteuid() === 0) {
    $app->useStoragePath($store = '/tmp/market-place-'.getmypid());
    mkdir("$store/app", 0770, true);
    chown("$store/app", 1234);
    chgrp("$store/app", 1235);
    $of = fn (string $path): array => [fileowner("$store/app/$path"), filegroup("$store/app/$path")];
    $is('the folder is made', "$store/app/private/market/packs", Market\Place::folder('packs'));
    $is('and handed over, with those above it', [[1234, 1235], [1234, 1235], [1234, 1235]], array_map($of, ['private', 'private/market', 'private/market/packs']));
    mkdir("$store/app/private/market/merged", 0700);
    file_put_contents("$store/app/private/market/merged/one.zip", 'x');
    file_put_contents("$store/outside", 'x');
    symlink("$store/outside", "$store/app/private/market/merged/link.zip");
    $is('one left behind belongs to root', [0, 0], $of('private/market/merged'));
    Market\Change::waits();
    clearstatcache();
    $is('the next minute repairs it', [[1234, 1235], [1234, 1235]], array_map($of, ['private/market/merged', 'private/market/merged/one.zip']));
    $is('nothing behind a link changes its owner', 0, fileowner("$store/outside"));
    chown("$store/app/private/market/packs", 4321);
    Market\Place::folder('packs');
    clearstatcache();
    $is('what belongs to somebody else stays so', 4321, $of('private/market/packs')[0]);
    Illuminate\Support\Facades\File::deleteDirectory($store);
}

echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
