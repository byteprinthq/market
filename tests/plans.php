<?php
// With Plans: what this extension does with a stand-in for \Plans\Plans. Writes nothing, needs no node.
// Run in a panel container, from a copy of this folder: php tests/plans.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
spl_autoload_register(static fn (string $c) => str_starts_with($c, 'Market\\') && is_file($f = dirname(__DIR__).'/php/'.str_replace('\\', '/', substr($c, 7)).'.php') ? require $f : null);
// The stand-in stands before the panel starts, so that an installed Plans is never asked. Without Plans = not enabled.
eval('namespace Plans; class Plans { public static function open($e, $s): bool { return $GLOBALS["open"]; } public static function limit($e, $s, $k): mixed { return $GLOBALS["wire"][$k] ?? null; } }');
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$GLOBALS['enabled'] = [];
$app->instance(Pterodactyl\Services\Extensions\ExtensionRepository::class, new class extends Pterodactyl\Services\Extensions\ExtensionRepository
{
    public function __construct() {}
    public function enabled(): Illuminate\Support\Collection { return collect($GLOBALS['enabled']); }
    // The settings of the owner are not under test: every setting has its default.
    public function settings(string $id): Pterodactyl\Services\Extensions\ExtensionSettings { return new Pterodactyl\Services\Extensions\ExtensionSettings('wire-none'); }
});

$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$server = new Pterodactyl\Models\Server;
$server->forceFill(['id' => 987654321, 'uuid' => '00000000-0000-4000-8000-00000000wire', 'egg_id' => 1]);
/** Plans is installed from here on, saying what is given here. */
$plans = function (array $plan = [], bool $open = true): void {
    $GLOBALS['enabled'] = ['plans' => true];
    $GLOBALS['wire'] = $plan;
    $GLOBALS['open'] = $open;
};
$defaults = json_decode((string) file_get_contents(dirname(__DIR__).'/plans.json'), true)['limits'];
use Market\{Allowed, Limits, Planner, Setup, Shelf, Trouble};

$says = function (callable $do): string {
    try { $do(); return 'ok'; } catch (Trouble $no) { return $no->why; }
};
$planner = (new ReflectionClass(Planner::class))->newInstanceWithoutConstructor();
(function () use ($server): void { $this->server = $server; })->call($planner);
$add = fn (string $source, string $type): string => $says(fn () => (new ReflectionMethod(Planner::class, 'add'))->invoke($planner, $source, 'x', null, $type, null, 0));
$pages = [['id' => 'modrinth', 'name' => 'Modrinth', 'types' => ['plugin', 'datapack']], ['id' => 'hangar', 'name' => 'Hangar', 'types' => ['plugin']]];

$is('without Plans: every kind', Limits::KINDS, Limits::kinds($server));
$is('without Plans: nothing taken from the page', $pages, Limits::offered($server, $pages));
$is('without Plans: the size of the settings', Shelf::limit(), Limits::bytes($server));
$is('without Plans: any size', 'ok', $says(fn () => Limits::size($server, PHP_INT_MAX, 'a')));
foreach ($defaults as $key => $one) { $is("without Plans the default of plans.json: $key", $one['default'], Allowed::limit($server, $key, $one['default'])); }

$plans(['kinds' => ['plugin'], 'sources' => ['modrinth'], 'size' => 5]);
$is('allowed', 'ok', $says(fn () => Limits::check($server, 'modrinth', 'plugin')));
$is('other kind, also for what a plugin needs', 'closed_kind', $add('modrinth', 'datapack'));
$is('other source, also for what a plugin needs', 'closed_source', $add('hangar', 'plugin'));
$is('a modpack', 'closed_kind', $says(fn () => Limits::check($server, 'modrinth', 'modpack')));
$is('the page shows only what is allowed', [['id' => 'modrinth', 'name' => 'Modrinth', 'types' => ['plugin']]], Limits::offered($server, $pages));
$is('smaller size', 5 * 1024 * 1024, Limits::bytes($server));
$is('just fits', 'ok', $says(fn () => Limits::size($server, 5 * 1024 * 1024, 'a')));
$is('too large, the number is named', 'too_big 5', (function () use ($server): string { try { Limits::size($server, 5 * 1024 * 1024 + 1, 'a'); return 'ok'; } catch (Trouble $no) { return $no->why.' '.$no->values['mb']; } })());
$plans(['size' => 100000]);
$is('never more than the setting', Shelf::limit(), Limits::bytes($server));
$plans(['kinds' => ['plugin']]);
$is('crossplay is a kind of its own', 'closed_kind', $says(fn () => Limits::kind($server, 'crossplay')));
$is('and add-ons of Bedrock too', 'closed_kind', $says(fn () => Limits::kind($server, 'addon')));
$plans(['kinds' => ['crossplay', 'addon']]);
$is('both allowed', ['ok', 'ok'], [$says(fn () => Limits::kind($server, 'crossplay')), $says(fn () => Limits::kind($server, 'addon'))]);
$plans(['kinds' => [], 'sources' => []]);
$is('nothing ticked', [], Limits::offered($server, $pages));
$code = fn (string $file): string => (string) file_get_contents(dirname(__DIR__)."/php/$file");
$is('search and versions ask', 1, preg_match('/function from\(.*?Limits::check/s', $code('BrowseController.php')));
$is('a pack is asked again when started', 1, preg_match('/function startPack\(.*?Limits::check.*?Limits::size.*?function dropPack/s', $code('ManageController.php')));

$is('every way in asks the plan', [1, 1, 3], [preg_match('/function set\(.*?Limits::kind.*?function off/s', $code('CrossplayController.php')), preg_match('/function show\(.*?Limits::kind.*?function set/s', $code('CrossplayController.php')), substr_count($code('AddonController.php'), "Limits::kind(\$server, 'addon')")]);
$is('and the way out never does', 0, preg_match('/function off\(((?!function check).)*Limits::/s', $code('CrossplayController.php')));
echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
