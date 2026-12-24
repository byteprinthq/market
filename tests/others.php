<?php

// Rust with uMod and Valheim with Thunderstore: one small thing each, really put into a server of its own and taken back.
// Needs the network. The games are never started: php others.php [keep]
use Market\{Node, Setup};
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Models\User;

require __DIR__.'/ask.php';
$admin = User::query()->where('root_admin', true)->first();
foreach ([['rust', 'plugin', 'umod', 'vanish', 'oxide/plugins/'], ['valheim', 'mod', 'thunderstore', 'ValheimModding-Jotunn', 'BepInEx/plugins/']] as [$software, $type, $source, $project, $folder]) {
    $server = own('Market other '.$software);
    Setup::choose($server, $software, null);
    $items = [['source' => $source, 'project' => $project, 'version' => null, 'type' => $type]];
    [$code, $one] = ask($admin, $server, 'GET', '/project', ['source' => $source, 'id' => $project, 'type' => $type]);
    [$code, $plan] = ask($admin, $server, 'POST', '/plan', ['items' => $items]);
    is("$software planned", 200, $code);
    echo $software, ': ', implode(', ', array_map(fn (array $item): string => "{$item['title']} {$item['number']} in {$item['path']}", $plan['items'] ?? [])), ' ', json_encode($plan['remarks'] ?? $plan), "\n";
    [$code, $said] = ask($admin, $server, 'POST', '/install', ['items' => $items, 'key' => $plan['key'] ?? '', 'agreed' => []]);
    is("$software started", 202, $code);
    if ($code !== 202) {
        echo json_encode($said), "\n";

        continue;
    }
    $change = settled($admin, $server, $said);
    is("$software done", 'done', $change['status']);
    $files = array_column(ask($admin, $server, 'GET', '/installed')[1]['files'], 'path');
    echo '  ', implode(', ', $files), "\n";
    is("$software is there", true, $files !== [] && array_filter($files, fn (string $path): bool => ! str_starts_with($path, $folder)) === []);
    $change = settled($admin, $server, ask($admin, $server, 'POST', "/changes/{$change['id']}/undo")[1]);
    is("$software taken back", 'undone', $change['status']);
    is("$software nothing left", null, (new Node($server))->stat(strtok($folder, '/')));
    if (($argv[1] ?? '') !== 'keep') {
        app(DeletesServers::class)->withForce()->delete($server);
    }
}
$valheim = Setup::settle(['software' => 'valheim', 'game' => null, 'world' => 'world', 'why' => [], 'plugins' => '']);
$mods = new Market\Sources\Thunderstore;
$found = array_column($mods->search($valheim, 'mod', ['q' => 'mod manager', 'sort' => 'downloads', 'tag' => '', 'fitting' => true, 'page' => 1])['hits'], 'id');
is('no programs among the mods', [true, false], [$found !== [], in_array('ebkr-r2modman', $found, true)]);
is('its project has a date', true, strtotime($mods->project('ValheimModding-Jotunn')['updated']) > 1500000000);
finish();
