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
DB::statement('create table market_changes (id integer primary key, server_id int, status text, updated_at text)');
$row = fn (string $status, int $ago) => DB::table('market_changes')->insert(['server_id' => 1, 'status' => $status, 'updated_at' => $then($ago)]);
$revive = fn () => (new Market\ReviveCommand)->handle();

$row('done', 60);
$row('running', 1);
$is('nothing waits: the command is not started', false, Market\Change::waits());
$is('and asking is one question', 1, $ask(fn () => Market\Change::waits())[1]);
$row('running', 10);
$is('one that got lost, as after a restart: the command is started', true, Market\Change::waits());
$is('and the change is queued again', 1, $ask($revive)[2]);
$is('the scheduler asks it', 1, preg_match("/command\\('market:revive'\\)->everyMinute\\(\\)->when\\(Change::waits/", (string) file_get_contents(dirname(__DIR__).'/php/MarketProvider.php')));
DB::statement('drop table market_changes');
$is('without its table: nothing, and no fault', false, Market\Change::waits());

echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
