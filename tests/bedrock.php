<?php

// What parses and calculates for Bedrock: settings in YAML, level.dat, manifests, archives of strangers and answers of strange ports.
// Inside a panel with Market installed: php bedrock.php
use Market\{AddonPack, Addons, Bedrock, Geyser, Level, Nested, Outside, Setup, Trouble};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$count = $bad = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$count, &$bad): void {
    $count++;
    if ($want !== $got) {
        $bad++;
        echo "WRONG $name\n  want ".substr((string) json_encode($want, 320), 0, 1500)."\n  got  ".substr((string) json_encode($got, 320), 0, 1500)."\n";
    }
};
$why = function (Closure $do): string {
    try {
        $do();
    } catch (Trouble $trouble) {
        return $trouble->why;
    }

    return 'fine';
};

// Settings in YAML: one entry changes, everything else stays as it was written.
$text = <<<'Y'
# Geyser
bedrock:
  # the port
  port: 19132 # mine
  clone-remote-port: true

  signaling:
    mode: builtin
    advertise-addresses:
      - old.example:1
      - 10.0.0.1:2
    # a remark
    nxs: {token: ''}
java:
  "auth-type": online
motd:
  list:
  - a
  - b
  last: 1
Y."\n";
$set = ['bedrock.port' => 25570, 'bedrock.clone-remote-port' => false, 'bedrock.signaling.advertise-addresses' => ['1.2.3.4:25570', '[2001:db8::1]:25570'], 'java.auth-type' => 'floodgate', 'bedrock.transport' => 'nethernet', 'gone.for.good' => 'x'];
$new = Nested::change($text, $set);
foreach ($set as $path => $value) {
    $is("yaml $path", $value, Nested::value($new, $path));
}
$is('yaml keeps the rest', [true, true, true, true, 'builtin', ['a', 'b']], [str_contains($new, '# Geyser'), str_contains($new, "  # the port\n"), str_contains($new, "    # a remark\n"), str_contains($new, "nxs: {token: ''}"), Nested::value($new, 'bedrock.signaling.mode'), Nested::value($new, 'motd.list')]);
$is('yaml a list at the height of its name', ['a', 'b', 1], [...Nested::value(Nested::change($text, ['motd.list' => ['a', 'b']]), 'motd.list'), Nested::value($new, 'motd.last')]);
$back = $new;
foreach (array_reverse(array_keys($set)) as $path) {
    $back = Nested::back($back, $path, Nested::raw($text, $path));
}
$is('yaml there and back', str_replace("\n\n", "\n", $text), str_replace("\n\n", "\n", str_replace("gone:\n  for:\n", '', $back)));
// Written anew by Geyser with other spaces: old lines go in where their neighbours stand now, deeper or less deep.
$raw = Nested::raw("bedrock:\n    signaling:\n        mode: a\n        list:\n            - b\n", 'bedrock.signaling');
$is('yaml back into fewer spaces', "bedrock:\n  signaling:\n      mode: a\n      list:\n          - b\n  port: 1\n", Nested::back("bedrock:\n  signaling: {}\n  port: 1\n", 'bedrock.signaling', $raw));
$is('yaml back into more', "bedrock:\n    port: 5 # mine\n    x: 1\n", Nested::back("bedrock:\n    port: 1\n    x: 1\n", 'bedrock.port', '  port: 5 # mine'));
$is('yaml from nothing', "bedrock:\n  port: 1\n  signaling:\n    advertise-addresses: []\njava:\n  auth-type: floodgate\n", Nested::change('', ['bedrock.port' => 1, 'bedrock.signaling.advertise-addresses' => [], 'java.auth-type' => 'floodgate']));
$is('yaml with Windows ends', "a: 2\r\nb: 1\r\n", Nested::change("a: 1\r\nb: 1\r\n", ['a' => 2]));
foreach (['on one line' => "bedrock: {port: 1}\n", 'not YAML' => "bedrock:\n\t- [", 'only a word' => 'hello'] as $name => $odd) {
    $is("yaml $name is left alone", 'config', $why(fn () => Nested::change($odd, ['bedrock.port' => 2])));
}

// level.dat, a real one of Bedrock Dedicated Server 1.26.71.1.
$level = (string) base64_decode((string) file_get_contents(__DIR__.'/level.b64'));
$is('level version', '1.26.71.1', Level::version($level));
$is('level experiments', 0, Level::experiments($level)['gametest'] ?? 0);
$on = Level::with($level, Addons::BETA);
$is('level switched on', [1, 1, 1], [Level::experiments($on)['gametest'], Level::experiments($on)['experiments_ever_used'], Level::experiments($on)['saved_with_toggled_experiments']]);
$is('level still the same world', ['1.26.71.1', strlen($on) - 8], [Level::version($on), unpack('V', $on, 4)[1]]);
$before = Level::experiments($level);
$is('level there and back', $level, Level::with($on, array_map(fn (string $name): ?int => $before[$name] ?? null, array_combine(array_keys(Addons::BETA), array_keys(Addons::BETA)))));
$nbt = fn (string $inside): string => pack('VV', 10, strlen($inside) + 4)."\x0a\x00\x00$inside\x00";
$is('level without the part gets one', ['a' => 1], Level::experiments(Level::with($nbt("\x08\x01\x00N\x01\x00x"), ['a' => 1])));
foreach (['empty' => '', 'short' => "\x0a", 'cut' => substr($level, 0, 900), 'a list of a billion' => $nbt("\x09\x01\x00a\x00\xff\xff\xff\x3f"), 'a negative length' => $nbt("\x07\x01\x00a\xff\xff\xff\xff"), 'too deep' => $nbt(str_repeat("\x0a\x01\x00a", 5000)), 'lists in lists' => $nbt("\x09\x01\x00a".str_repeat("\x09\x01\x00\x00\x00", 5000)), 'text' => str_repeat('hello world ', 40)] as $name => $odd) {
    $is("level $name", [null, 'level'], [Level::version($odd), $why(fn () => Level::with($odd, ['a' => 1]))]);
}
// Sixty parts inside one another with five thousand switches each: once more than the queue may use, for a file of two megabytes.
$inside = '';
$switches = implode('', array_map(fn (int $at): string => "\x01\x02\x00".pack('v', $at)."\x01", range(1, 4990)));
for ($at = 0; $at < 60; $at++) {
    $inside = $switches."\x0a\x01\x00a$inside\x00";
}
$odd = $nbt($inside);
unset($inside, $switches);
memory_reset_peak_usage();
$had = memory_get_usage();
$is('level with everything in it', [null, []], [Level::version($odd), Level::experiments($odd)]);
$is('and little memory', true, memory_get_peak_usage() - $had < 16 * 1024 * 1024);
unset($odd);

// Manifests.
$manifest = fn (array $more = [], array $head = []): string => (string) json_encode($more + ['format_version' => 2, 'header' => $head + ['name' => 'Thing', 'description' => 'What it does', 'uuid' => '11111111-2222-4333-8444-555555555555', 'version' => [1, 2, 3], 'min_engine_version' => [1, 21, 0]], 'modules' => [['type' => 'data', 'uuid' => '21111111-2222-4333-8444-555555555555', 'version' => [1, 0, 0]]]]);
$is('manifest', ['type' => 'behavior', 'id' => '11111111-2222-4333-8444-555555555555', 'version' => '1.2.3', 'name' => 'Thing', 'text' => 'What it does', 'min' => '1.21.0', 'script' => false, 'beta' => false, 'needs' => []], AddonPack::manifest($manifest()));
$is('manifest with notes and commas', 'Thing // no note', AddonPack::manifest("\xEF\xBB\xBF// first\n".str_replace(['"Thing"', '"format_version":2'], ['"Thing // no note"', "/* two\n lines */ \"format_version\":2"], substr($manifest(), 0, -1)).",\n}")['name'] ?? null);
$is('manifest of a resource pack in words', ['resource', '3.0.0-beta'], array_values(array_intersect_key(AddonPack::manifest($manifest(['modules' => [['type' => 'resources']]], ['version' => '3.0.0-beta'])), ['type' => 1, 'version' => 1])));
$needy = AddonPack::manifest($manifest(['modules' => [['type' => 'script']], 'dependencies' => [['uuid' => '31111111-2222-4333-8444-555555555555', 'version' => [1, 0, 0]], ['module_name' => '@minecraft/server', 'version' => '2.4.0-beta'], 'x', ['uuid' => 5]]]));
$is('manifest needs', [[['id' => '31111111-2222-4333-8444-555555555555', 'version' => '1.0.0']], true, true], [$needy['needs'], $needy['beta'], $needy['script']]);
$is('manifest name in colour', 'Red X', AddonPack::manifest($manifest(head: ['name' => "\u{00A7}cRed\n\u{202E}X"]))['name']);
foreach (['template' => 'world_template', 'skin' => 'skin_pack', 'other' => 'something'] as $type => $module) {
    $is("manifest $type", $type, AddonPack::manifest($manifest(['modules' => [['type' => $module]]]))['type']);
}
foreach (['no JSON' => '{', 'a list' => '[]', 'no id' => $manifest(head: ['uuid' => '../../x']), 'an id with a line' => $manifest(head: ['uuid' => "11111111-2222-4333-8444-555555555555\n"]), 'no modules' => (string) json_encode(['header' => ['uuid' => '11111111-2222-4333-8444-555555555555']]), 'a thousand deep' => str_repeat('[', 1000)] as $name => $odd) {
    $is("manifest $name", null, AddonPack::manifest($odd));
}

// Files that are made to be read for ever: a stranger's words may cost a moment, never the minute of the queue.
$quick = function (string $name, mixed $want, Closure $do) use ($is): void {
    $began = hrtime(true);
    $got = $do();
    $is("quick: $name", [$want, true], [$got, hrtime(true) - $began < 1_000_000_000]);
};
$quick('a word that never ends', null, fn () => AddonPack::manifest('"'.str_repeat('\\"', 131000)));
$quick('and one with half a sign at its end', null, fn () => AddonPack::manifest('"'.str_repeat('\\"', 131000).'\\'));
$quick('notes that never end', null, fn () => AddonPack::manifest(str_repeat('/*', 131000)));
$quick('a million tabs', 'x', fn () => trim((string) AddonPack::said('pack.name='.str_repeat("\t", 1_000_000).'x', 'pack.name')));
$is('words of a pack', ['My Pack', 'a', '', null], array_map(fn (string $key): ?string => AddonPack::said("x=1\r\npack.name=My Pack\t\t#a note\r\nb=a\nempty=\n", $key), ['pack.name', 'b', 'empty', 'ack.name']));

// Archives.
$temp = [];
$zip = function (array $files) use (&$temp): string {
    $path = $temp[] = (string) tempnam(sys_get_temp_dir(), 'bedrocktest');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($files as $name => $text) {
        $zip->addFromString((string) $name, $text);
    }
    $zip->close();

    return $path;
};
$other = $manifest(['modules' => [['type' => 'resources']]], ['uuid' => '41111111-2222-4333-8444-555555555555', 'name' => 'Looks']);
$pack = AddonPack::open($zip(['manifest.json' => $manifest(), 'functions/a.mcfunction' => 'say a']), 'thing.mcpack');
$is('one pack', [1, 2, 'Thing'], [count($pack->packs()), $pack->packs()[0]['files'], $pack->packs()[0]['name']]);
$inner = fn (array $files): string => (string) file_get_contents($zip($files));
$addon = $zip(['bp.mcpack' => $inner(['manifest.json' => $manifest(), 'a.txt' => 'a']), 'rp/manifest.json' => $other, 'rp/subpacks/x/manifest.json' => $other, 'rp/big.png' => str_repeat("\x89PNG", 400000), '__MACOSX/rp/._x' => 'x', 'readme.txt' => 'x']);
$pack = AddonPack::open($addon, 'both.mcaddon');
$two = array_column($pack->packs(), 'name');
sort($two);
$is('an add-on of two', ['Looks', 'Thing'], $two);
$looks = array_find($pack->packs(), fn (array $one): bool => $one['name'] === 'Looks');
$out = $temp[] = (string) tempnam(sys_get_temp_dir(), 'bedrocktest');
$pack->gather($looks['key'], '.market/x/new/1', $out);
$made = new ZipArchive;
$made->open($out);
$names = array_map(fn (int $at): string => $made->getNameIndex($at), range(0, $made->numFiles - 1));
sort($names);
$is('the clean archive', [['.market/x/new/1/big.png', '.market/x/new/1/manifest.json', '.market/x/new/1/subpacks/x/manifest.json'], 1600000], [$names, $made->statName('.market/x/new/1/big.png')['size']]);
$made->getExternalAttributesName('.market/x/new/1/big.png', $system, $rights);
$is('no rights to run', 0100644, $rights >> 16);
$named = AddonPack::open($zip(['P/manifest.json' => $manifest(head: ['name' => 'pack.name', 'description' => 'pack.description']), 'P/texts/en_US.lang' => "pack.name=My Pack\t#x\r\npack.description=Does\r\n"]), 'x.zip')->packs()[0];
$is('a name out of its own words', ['My Pack', 'Does'], [$named['name'], $named['text']]);
$many = $twice = [];
for ($at = 0; $at < 41; $at++) {
    $many["p$at/manifest.json"] = $manifest();
}
$deep = $inner(['a.mcpack' => $inner(['b.mcpack' => $inner(['c.mcpack' => $inner(['manifest.json' => $manifest()])])])]);
file_put_contents($deeper = $temp[] = (string) tempnam(sys_get_temp_dir(), 'bedrocktest'), $deep);
$bomb = $zip(['manifest.json' => $manifest(), 'a.bin' => str_repeat("\0", 1000000)]);
$raw = (string) file_get_contents($bomb);
// The archive says that a file has ten bytes, and it has a million.
$lie = str_replace(pack('V', 1000000), pack('V', 10), $raw);
file_put_contents($liar = $temp[] = (string) tempnam(sys_get_temp_dir(), 'bedrocktest'), $lie);
$huge = str_replace(pack('V', 1000000), pack('V', 0xF0000000), $raw);
file_put_contents($giant = $temp[] = (string) tempnam(sys_get_temp_dir(), 'bedrocktest'), $huge);
foreach ([
    'no zip' => ['addon_odd', __FILE__], 'nothing in it' => ['addon_none', $zip(['readme.txt' => 'x'])], 'a way out' => ['pack_path', $zip(['manifest.json' => $manifest(), '../../server.properties' => 'x'])],
    'an absolute path' => ['pack_path', $zip(['manifest.json' => $manifest(), '/etc/x' => 'x'])], 'a way out of Windows' => ['pack_path', $zip(['manifest.json' => $manifest(), '..\\x' => 'x'])],
    'the letter case' => ['twice', $zip(['manifest.json' => $manifest(), 'A.json' => 'x', 'a.json' => 'y'])], 'a program' => ['addon_program', $zip(['manifest.json' => $manifest(), 'x/run.sh' => 'x'])],
    'a broken manifest' => ['addon_manifest', $zip(['manifest.json' => '{'])], 'too many packs' => ['addon_many', $zip($many)], 'archives in archives' => ['addon_deep', $deeper], 'four gigabytes' => ['addon_large', $giant],
] as $name => [$want, $file]) {
    $is("archive: $name", $want, $why(fn () => AddonPack::open($file, 'x.mcpack')));
}
$is('archive: larger than it says', 'addon_odd', $why(function () use ($liar): void {
    $pack = AddonPack::open($liar, 'x.mcpack');
    $pack->gather($pack->packs()[0]['key'], 'x', (string) tempnam(sys_get_temp_dir(), 'bedrocktest'));
}));
$is('a list for a world', "[\n    {\n        \"pack_id\": \"a\",\n        \"version\": [\n            1,\n            2,\n            3\n        ]\n    },\n    {\n        \"pack_id\": \"b\",\n        \"version\": \"1.0.0-beta\"\n    }\n]\n", Addons::write([['id' => 'a', 'version' => '1.2.3'], ['id' => 'b', 'version' => '1.0.0-beta']]));
$is('a list keeps what it does not know', [['pack_id' => 'A', 'x' => 1, 'version' => [1, 0]], ['pack_id' => 'b', 'version' => [2, 0, 0], 'x' => 2]], json_decode(Addons::write([['id' => 'a', 'version' => '1.0', 'entry' => ['pack_id' => 'A', 'x' => 1, 'version' => [1, 0]]], ['id' => 'b', 'version' => '2.0.0', 'entry' => ['pack_id' => 'B', 'x' => 2, 'version' => [1, 0, 0]]]]), true));

// The answer of a port.
$is('a port of Geyser', ['version' => '26.71', 'name' => 'A Minecraft Server', 'players' => 0, 'most' => 20], Bedrock::read('{"dataVersion":7,"name":"\"A Minecraft Server\"","protocol":2259,"version":"26.71","level":"x","players":0,"maxPlayers":20,"gameType":0}'));
foreach (['a web page' => '<html>', 'other JSON' => '{"status":"ok"}', 'a list' => '[1]', 'words as a version' => '{"protocol":1,"version":"<b>x</b>"}', 'very deep' => str_repeat('[', 5000)] as $name => $odd) {
    $is("a port with $name", null, Bedrock::read($odd));
}
$is('addresses others can reach', [true, true, false, false, false, false], array_map(Bedrock::usable(...), ['1.2.3.4', '192.168.1.5', '127.0.0.1', '0.0.0.0', '::1', 'example.com']));

// Which software it is for, and names of files.
$is('platforms', ['spigot', 'spigot', 'velocity', 'bungeecord', 'fabric', 'neoforge', null, null, null, null], array_map(Geyser::platform(...), ['paper', 'folia', 'velocity', 'waterfall', 'fabric', 'neoforge', 'forge', 'vanilla', 'bedrock', null]));
$is('files put there by hand', [true, true, true, true, true, false, false, false], array_map(fn (string $name): bool => preg_match(Geyser::NAMED, $name) === 1, ['Geyser-Spigot.jar', 'geyser-spigot (1).jar', 'floodgate-spigot.jar', 'Geyser-Fabric-2.13.0-b1357.jar', 'floodgate.jar', 'GeyserSkinManager.jar', 'FloodgatePlaceholders.jar', 'geyser-spigot.jar.disabled']));
$is('and other plugins that begin alike', [true, true, true, true, false, false], array_map(fn (string $name): bool => preg_match(Geyser::NAMED, $name) === 1, ['floodgate-2.2.4.jar', 'floodgate (1).jar', 'floodgate-bungeecord.jar', 'Floodgate-Fabric-2.2.6-b54.jar', 'floodgate-linker.jar', 'floodgate-mysql-database.jar']));
$is('an egg for Bedrock', ['bedrock', 'bedrock', 'paper', 'vanilla'], array_map(Setup::named(...), ['Vanilla Bedrock ./bedrock_server', 'Bedrock Dedicated Server', 'Paper with Bedrock players', 'Vanilla Minecraft']));
foreach (['https://ex\u{0430}mple.com/x', 'https://a_b.example/', 'https://1.2.3.4.5../', 'https://%6cocalhost/', "https://exa\u{00AD}mple.com/", 'https://2130706433/'] as $url) {
    $url = json_decode('"'.str_replace('"', '', $url).'"') ?? $url;
    $is("no address $url", 'address', $why(fn () => Outside::get($url)));
}

array_map(fn (string $path): bool => @unlink($path), [...$temp, ...glob(sys_get_temp_dir().'/bedrocktest*')]);
echo $bad ? "$bad of $count wrong\n" : "$count fine\n";
exit($bad ? 1 : 0);
