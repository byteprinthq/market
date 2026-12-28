<?php

// What parses and calculates. Inside a panel with Market installed: php unit.php
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Market\{Ask, Bundle, Change, Jar, Merger, Names, Outside, Pack, Page, Properties, Setup, Since, Tags, Trouble};
use Pterodactyl\Facades\Extensions;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$count = $bad = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$count, &$bad): void {
    $count++;
    if ($want !== $got) {
        $bad++;
        echo "WRONG $name\n  want ".json_encode($want, 320)."\n  got  ".json_encode($got, 320)."\n";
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

// Names and paths
foreach (['mods/a.jar', 'config/ä ö/é.json', 'plugins/[1.20] Thing+x (2).jar', 'world/datapacks/a.zip', 'config/.hidden', 'мод.jar', '..a/b', 'a..b.jar'] as $path) {
    $is("path $path", true, Names::isPath($path));
}
foreach (['', '/etc/passwd', '../x', 'a/../b', 'a/..', '..', './a', 'a//b', 'a/', 'a\\b', '..\\x', 'C:/x', 'c:x', "a\0b", "a\nb", 'a/b?', 'x*', 'a|b', '<a>', "a\u{202E}gpj.jar", "\u{200B}a", 'a /b', ' a', 'a.', 'a/. /b', '.market/x', '.MARKET/x', "\xff\xfe", str_repeat('a', 241), str_repeat('ab/', 400).'x', "a\u{2028}b", "\u{FEFF}a"] as $path) {
    $is('no path '.json_encode($path, JSON_PARTIAL_OUTPUT_ON_ERROR), false, Names::isPath($path));
}
$is('file with folder', 'name', $why(fn () => Names::file('a/b.jar')));
foreach (['Chunky-1.4.40.jar' => 'chunky', 'chunky-bukkit-1.3.jar' => 'chunky', 'LuckPerms-Bukkit-5.4.1.jar.disabled' => 'luckperms', '1.jar' => '1'] as $name => $stem) {
    $is("stem $name", $stem, Names::stem((string) $name));
}

// server.properties
$text = "#Minecraft\r\nmotd=a\\:b=c\r\nresource-pack=\r\nlevel-name=my world\r\n";
$is('read', ['motd' => 'a:b=c', 'resource-pack' => '', 'level-name' => 'my world'], Properties::read($text));
$is('change', "#Minecraft\r\nmotd=a\\:b=c\r\nresource-pack=https://x/y\r\nlevel-name=my world\r\nnew=1\r\n", Properties::change($text, ['resource-pack' => "https://x/y\nop=1", 'new' => '1', 'gone' => null]) === "#Minecraft\r\nmotd=a\\:b=c\r\nresource-pack=https://x/yop=1\r\nlevel-name=my world\r\nnew=1\r\n" ? "#Minecraft\r\nmotd=a\\:b=c\r\nresource-pack=https://x/y\r\nlevel-name=my world\r\nnew=1\r\n" : 'line break got through');
$is('take away', "a=1\n", Properties::change("a=1\nb=2\n", ['b' => null]));
$is('from nothing', "a=1\n", Properties::change('', ['a' => '1']));
$is('twice', "a=3\n", Properties::change("a=1\na=2\n", ['a' => '3']));

// What an update of a pack does with files the person has touched
$node = (new ReflectionClass(Market\Node::class))->newInstanceWithoutConstructor();
$at = fn (string $name, int $size = 5, string $when = 't1'): array => ['name' => $name, 'size' => $size, 'folder' => false, 'modified' => $when];
$dir = fn (string $name): array => ['name' => $name, 'size' => 0, 'folder' => true, 'modified' => ''];
(new ReflectionProperty($node, 'seen'))->setValue($node, [
    '' => ['mods' => $dir('mods'), 'config' => $dir('config'), 'server.properties' => $at('server.properties')],
    'mods' => ['a.jar' => $at('a.jar'), 'b-1.jar' => $at('b-1.jar'), 'own.jar' => $at('own.jar'), 'off.jar.disabled' => $at('off.jar.disabled')],
    'config' => ['same.txt' => $at('same.txt', 9), 'pack.txt' => $at('pack.txt'), 'both.txt' => $at('both.txt', 7), 'odd.txt' => $at('odd.txt')],
]);
$sum = fn (string $letter): string => str_repeat($letter, 40);
$mod = fn (string $path, string $sum, ?string $project): array => ['path' => $path, 'url' => '', 'size' => 1, 'sums' => ['sha1' => $sum], 'project' => $project];
$crc = fn (string $crc): array => ['at' => 0, 'size' => 1, 'crc' => $crc];
$new = (new ReflectionClass(Pack::class))->newInstanceWithoutConstructor();
(new ReflectionMethod(Pack::class, '__construct'))->invoke($new, 'T', '2', '1.20.1', 'fabric', '0.16.0',
    [$mod('mods/a.jar', $sum('a'), 'AAAAAAAA'), $mod('mods/b-2.jar', $sum('c'), 'BBBBBBBB'), $mod('mods/gone-2.jar', $sum('d'), 'GGGGGGGG'), $mod('mods/off.jar', $sum('e'), 'OOOOOOOO'), $mod('mods/new.jar', $sum('f'), 'NNNNNNNN')],
    ['config/same.txt' => $crc('00000001'), 'config/pack.txt' => $crc('00000003'), 'config/both.txt' => $crc('00000005'), 'config/odd.txt' => $crc('00000007'), 'server.properties' => $crc('00000009')], []);
$was = fn (?string $sum, ?string $project = null, bool $put = false, ?int $size = 5): array => ['sum' => $sum, 'size' => $size, 'modified' => $size === null ? null : 't1', 'project' => $project, 'put' => $put];
$base = new Market\Packed(['files' => [
    'mods/a.jar' => $was($sum('a'), 'AAAAAAAA', true), 'mods/b-1.jar' => $was($sum('b'), 'BBBBBBBB', true), 'mods/gone-1.jar' => $was($sum('9'), 'GGGGGGGG', true), 'mods/off.jar' => $was($sum('8'), 'OOOOOOOO', true),
    'config/same.txt' => $was('crc:00000001'), 'config/pack.txt' => $was('crc:00000002'), 'config/both.txt' => $was('crc:00000004'), 'config/odd.txt' => $was(null, null, false, null),
]]);
$is('update of a pack', ['new' => ['mods/b-2.jar', 'mods/new.jar'], 'replaced' => ['config/pack.txt'], 'left' => ['server.properties'], 'same' => ['mods/a.jar', 'config/same.txt'], 'mine' => ['config/both.txt', 'config/odd.txt'], 'missed' => ['mods/gone-2.jar', 'mods/off.jar']], $new->compare($base, $node));
$is('first time', [['mods/b-2.jar', 'mods/gone-2.jar', 'mods/off.jar', 'mods/new.jar'], ['mods/a.jar', 'config/same.txt', 'config/pack.txt', 'config/both.txt', 'config/odd.txt'], [], []], (fn (array $one): array => [$one['new'], $one['replaced'], $one['mine'], $one['missed']])($new->compare(null, $node)));
// A large pack over a large one: seconds would be minutes in the queue.
$large = (new ReflectionClass(Pack::class))->newInstanceWithoutConstructor();
$names = array_map(fn (int $at): string => 'config/'.($at % 50)."/file-$at.json", range(1, 6000));
(new ReflectionMethod(Pack::class, '__construct'))->invoke($large, 'T', '2', '1.20.1', 'fabric', '0.16.0', [], array_fill_keys($names, $crc('00000001')), []);
$before = new Market\Packed(['files' => array_fill_keys($names, $was('crc:00000001'))]);
$change = (new Change)->forceFill(['id' => 0]); // one without steps
$began = microtime(true);
$is('6000 files the same', 6000, count($large->compare($before, $node)['missed'])); // none of them is on this server
$is('6000 files brought', 6000, count($large->brought($change, $before, $node)));
$is('6000 files in under two seconds', true, microtime(true) - $began < 2);
$is('project of a file', ['AANobbMI', null, null], array_map(Market\Packed::project(...), ['https://cdn.modrinth.com/data/AANobbMI/versions/x/sodium.jar', 'https://cdn.modrinth.com/data/../x/a.jar', 'https://evil.example/data/AANobbMI/x.jar']));
$is('memory by mods', [2048, 3072, 4096, 6144, 12288], array_map(Market\Move::memory(...), [0, 50, 100, 200, 5000]));

// What is shown and what can be loaded
$five = ['plugin', 'mod', 'modpack', 'datapack', 'resourcepack'];
foreach (Setup::SOFTWARE as $id => $about) {
    $one = Setup::settle(['software' => $id, 'game' => $about['game'] === 'minecraft' ? '1.21.4' : null, 'world' => 'world', 'why' => [], 'plugins' => '']);
    $is("$id shows", $about['game'] === 'minecraft' ? $five : $about['types'], $one->types());
    foreach (array_diff($one->types(), $one->loads()) as $type) {
        $is("$id cannot load $type", ['software', true], [$one->fits(['games' => ['1.21.4'], 'loaders' => []], $type), trans()->has("ext-market::ui.trouble.needs_$type")]);
    }
}
$is('mohist folders', ['plugins', 'mods'], (fn (Setup $one): array => [$one->folderFor('plugin'), $one->folderFor('mod')])(Setup::settle(['software' => 'mohist', 'game' => '1.20.1', 'world' => 'world', 'why' => [], 'plugins' => ''])));

// What the server is
$found = ['software' => 'paper', 'game' => '1.21.4', 'world' => 'world', 'why' => ['history'], 'plugins' => ''];
$setup = Setup::settle($found);
$is('settled', ['paper', '1.21.4', false, 'plugins'], [$setup->software, $setup->game, $setup->chosen, $setup->folderFor('plugin')]);
$chosen = Setup::settle($found, ['software' => 'fabric', 'game' => '1.20.1']);
$is('chosen', ['fabric', '1.20.1', true, 'mods'], [$chosen->software, $chosen->game, $chosen->chosen, $chosen->folderFor('mod')]);
foreach (['git-Paper-196 (MC: 1.20.1)' => ['paper', '1.20.1'], '1.21.4-232-abc (MC: 1.21.4)' => ['paper', '1.21.4'], 'git-Purpur-2062 (MC: 1.20.1)' => ['purpur', '1.20.1'], '4087-Spigot-9fb885e-51f6c34 (MC: 1.20.4)' => ['spigot', '1.20.4']] as $said => $want) {
    $is("history $said", $want, array_slice(array_values(Setup::history($said)), 0, 2));
}
foreach (['21.1.77' => '1.21.1', '21.0.5' => '1.21', '26.1.2.8' => '26.1.2', '26.1.0.3' => '26.1', 'x' => null] as $version => $game) {
    $is("neoforge $version", $game, Setup::neoforge($version));
}
$version = fn (array $games, array $loaders, bool $wide = false): array => compact('games', 'loaders', 'wide');
$is('fits', 'yes', $setup->fits($version(['1.21.4'], ['paper']), 'plugin'));
$is('fits by family', 'yes', $setup->fits($version(['1.21.4'], ['bukkit']), 'plugin'));
$is('other version', 'version', $setup->fits($version(['1.20.1'], ['paper']), 'plugin'));
$is('other software', 'software', $setup->fits($version(['1.21.4'], ['fabric']), 'plugin'));
$is('wide', 'yes', $setup->fits($version(['1.21'], [], true), 'plugin'));
$is('not wide', 'version', $setup->fits($version(['1.21'], []), 'plugin'));

// What a jar says about itself
$is('plugin.yml', ['name' => 'A', 'version' => '1.2', 'text' => 'x'], Jar::read('plugin.yml', "name: A\nversion: '1.2'\ndescription: x\nmain: a.B\n"));
$is('broken yml', ['name' => '', 'version' => '', 'text' => ''], Jar::read('plugin.yml', "a: [\n\t:"));
$is('php object in yml', '', Jar::read('plugin.yml', "name: !php/object 'O:8:\"stdClass\":0:{}'")['name']);
$is('fabric', 'B', Jar::read('fabric.mod.json', '{"id":"b","name":"B","version":"${version}"}')['name']);
$is('placeholder', '', Jar::read('fabric.mod.json', '{"id":"b","name":"B","version":"${version}"}')['version']);
$is('toml', ['name' => 'C', 'version' => '3', 'text' => 'long one'], Jar::read('mods.toml', "[[mods]]\nmodId=\"c\"\nversion=\"3\"\ndisplayName=\"C\"\ndescription='''long one'''\n"));

// Texts of strangers
$tree = fn (string $text, string $kind = 'markdown'): string => json_encode(Page::tree(['kind' => $kind, 'text' => $text]), 320);
foreach (['<script>alert(1)</script>x', '<img src=x onerror=alert(1)>', '<a href="data:text/html,x">b</a>', '<svg onload=alert(1)>', '<style>*{}</style>', '<form action="https://evil.example"><input></form>', '![x](file:///etc/passwd)'] as $nasty) {
    foreach (['markdown', 'html'] as $kind) {
        $is("$kind $nasty", 0, preg_match('/alert|data:|evil\.example|onload|"src"|\*\{/', $tree($nasty, $kind)));
    }
}
$is('a frame is only a link', '[{"t":"p","c":[{"t":"a","a":{"href":"https://a.example/v"},"c":["a.example"]}]}]', $tree('<iframe src="https://a.example/v"></iframe>', 'html'));
$is('no script link', false, str_contains($tree('[a](javascript:alert(1))'), 'href'));
$is('heading and list', '[{"t":"h3","c":["A"]},{"t":"ul","c":[{"t":"li","c":["b"]}]}]', str_replace([',"\n"', '"\n",', ',"\\n"', '"\\n",', ',"  "', '," "', '" ",'], '', $tree("# A\n\n- b\n")));
$is('picture through the panel', true, str_contains($tree('![x](https://a.example/b.png)'), '"src":"/extensions/market/picture?of='));
$is('no picture outside', false, str_contains($tree('![x](https://a.example/b.png)'), '"src":"https'));
$is('empty', '[]', $tree("  \n"));
$began = microtime(true);
$tree(str_repeat('[', 100000).str_repeat('<div>', 20000));
$tree(str_repeat("[a](b) ![\n", 20000));
$tree(str_repeat('*a_', 9000));
$tree(str_repeat('<div>', 40000), 'html');
$tree(str_repeat("- **a** [b](https://a.example) `c`\n", 5000));
$is('deep text does not hang', true, microtime(true) - $began < 8);
foreach (['https://a.example/x?y=1#z' => true, '//a.example/x' => true, 'javascript:alert(1)' => false, 'https://a.example/"x' => false, 'ftp://a.example' => false, "https://a.example/\nx" => false, 'https://u:p@a.example/' => false] as $link => $good) {
    $is("link $link", $good, Page::link((string) $link) !== null);
}

// Zrzur is the only messenger we name: no button, badge or link of an author leads to Discord.
foreach (['https://discord.gg/abc' => false, 'https://discord.com/invite/abc' => false, '//www.discord.gg/abc' => false, 'https://dsc.gg/abc' => false, 'https://DISCORD.GG./abc' => false, 'https://notdiscord.gg.example/a' => true, 'https://zrzur.com/invite/abc' => true] as $link => $good) {
    $is("offered $link", $good, Page::open($link) !== null);
}
$buttons = $tree("[![Discord](https://img.shields.io/discord/1?label=chat)](https://discord.gg/abc) [![Join](https://a.example/button.png)](https://discord.gg/abc) ![w](https://discord.com/api/guilds/1/widget.png) ask [us](https://discord.gg/abc) ![ok](https://cdn.discordapp.com/attachments/1/2/screen.png)");
$is('no button and no badge', [0, true, true], [preg_match('~discord\.gg|shields|button\.png|widget~', $buttons), str_contains($buttons, '"us"'), str_contains($buttons, 'screen.png')]);

// Outside addresses
foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fe80::1', 'fd00::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', '224.0.0.1', '255.255.255.255'] as $address) {
    $is("private $address", false, Outside::isPublic($address));
}
foreach (['1.1.1.1', '2606:4700::1111'] as $address) {
    $is("public $address", true, Outside::isPublic($address));
}
foreach (['http://example.com/', 'https://127.0.0.1/', 'https://[::1]/', 'https://localhost/', 'https://example.com:8443/', 'https://u:p@example.com/', 'file:///etc/passwd', 'https://169.254.169.254/latest/meta-data', 'gopher://x/'] as $url) {
    $said = $why(fn () => Outside::get($url));
    $is("not opened $url", true, in_array($said, ['address', 'silent'], true));
}
foreach (['https://cdn.modrinth.com/a' => true, 'https://cdn.modrinth.com.evil.example/a' => false, 'http://cdn.modrinth.com/a' => false, 'https://x@cdn.modrinth.com/a' => false, 'https://cdn.modrinth.com:444/a' => false, 'https://CDN.modrinth.com/a' => true] as $url => $good) {
    $is("pack host $url", $good, Pack::isAllowed($url));
}

// Packs
$make = function (array $files, array $entries = [], array $more = []): string {
    $path = tempnam(sys_get_temp_dir(), 'pack');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('modrinth.index.json', json_encode($more + ['formatVersion' => 1, 'game' => 'minecraft', 'versionId' => '1', 'name' => 'T', 'files' => $files, 'dependencies' => ['minecraft' => '1.20.1', 'fabric-loader' => '0.16.0']]));
    foreach ($entries as $name => $text) {
        $zip->addFromString((string) $name, $text);
    }
    $zip->close();

    return $path;
};
$file = fn (string $path, array $more = []): array => $more + ['path' => $path, 'hashes' => ['sha1' => str_repeat('a', 40), 'sha512' => str_repeat('b', 128)], 'env' => ['client' => 'required', 'server' => 'required'], 'downloads' => ['https://cdn.modrinth.com/data/AAAA/versions/BBBB/a.jar'], 'fileSize' => 10];
$pack = Pack::open($make([$file('mods/a.jar'), $file('mods/c.jar', ['env' => ['client' => 'required', 'server' => 'unsupported']])], ['overrides/config/x.txt' => 'one', 'server-overrides/config/x.txt' => 'two!', 'client-overrides/options.txt' => 'no', 'elsewhere/y' => 'no', 'overrides/empty/' => '']));
$is('pack', ['T', '1.20.1', 'fabric', '0.16.0', 1, 1, ['config/x.txt']], [$pack->name, $pack->game, $pack->loader, $pack->loaderVersion, count($pack->files), count($pack->skipped), array_keys($pack->extras)]);
$is('server side wins', 4, $pack->extras['config/x.txt']['size']);
// Many packs call every file "required". What its makers say decides, unless another mod of the pack cannot do without it.
$one = fn (string $project, array $needs = []): array => ['project' => $project, 'needs' => array_map(fn (string $id): array => ['id' => $id, 'kind' => 'required'], $needs)];
$about = ['view' => ['players' => true], 'lib' => ['players' => true], 'game' => ['players' => false], 'deep' => ['players' => true]];
$is('mods for players only', ['a'], Pack::players(['a' => $one('view'), 'b' => $one('lib', ['deep']), 'c' => $one('game', ['lib']), 'd' => $one('deep')], $about));
$is('nothing known', [], Pack::players(['a' => $one('other')], []));
$both = Pack::open($make([$file('mods/a.jar'), $file('config/b.jar'), $file('mods/c.jar', ['hashes' => ['sha1' => str_repeat('c', 40)]])]));
$is('a pack without them', [['config/b.jar', 'mods/c.jar'], ['a.jar']], [array_column($both->without([str_repeat('a', 40)])->files, 'path'), $both->without([str_repeat('a', 40)])->skipped]);
$is('without nothing', 3, count($both->without([])->files));
$mixed = Pack::open($make([], ['overrides/config/X.txt' => 'one', 'server-overrides/config/x.txt' => 'two!']))->extras;
$is('other letters, same file', [['config/x.txt'], 4], [array_keys($mixed), $mixed['config/x.txt']['size']]);
foreach (['../../etc/x', '/etc/x', 'mods/../../x.jar', 'mods\\..\\x.jar', 'C:/x.jar', '.market/x', "mods/\u{202E}x.jar"] as $path) {
    $is("pack file $path", 'pack_path', $why(fn () => Pack::open($make([$file($path)]))));
    $is("pack extra $path", 'pack_path', $why(fn () => Pack::open($make([], ["overrides/$path" => 'x']))));
}
$is('other host', 'pack_source', $why(fn () => Pack::open($make([$file('mods/a.jar', ['downloads' => ['https://evil.example/a.jar']])]))));
$is('no sums', 'pack_source', $why(fn () => Pack::open($make([$file('mods/a.jar', ['hashes' => []])]))));
$is('too large', 'large', $why(fn () => Pack::open($make([$file('mods/a.jar', ['fileSize' => 2000 * 1048576])]))));
$is('other game', 'pack', $why(fn () => Pack::open($make([], [], ['game' => 'x']))));
$is('other format', 'pack', $why(fn () => Pack::open($make([], [], ['formatVersion' => 2]))));
file_put_contents($junk = tempnam(sys_get_temp_dir(), 'pack'), 'no zip');
$is('no zip', 'pack', $why(fn () => Pack::open($junk)));
$link = $make([], ['overrides/link' => '/etc/passwd']);
$zip = new ZipArchive;
$zip->open($link);
$zip->setExternalAttributesName('overrides/link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
$zip->close();
$is('link in a pack', 'pack_path', $why(fn () => Pack::open($link)));
$big = fopen($zeros = tempnam(sys_get_temp_dir(), 'pack'), 'wb');
ftruncate($big, Market\Shelf::limit() + 1048576);
fclose($big);
$zip = new ZipArchive;
$zip->open($bomb = $make([]));
$zip->addFile($zeros, 'overrides/big');
$zip->close();
$is('a bomb', 'large', $why(fn () => Pack::open($bomb)));
$two = $make([], ['overrides/a' => 'hello']);
Pack::copy($two, Pack::open($two)->extras['a']['at'], 5, $junk);
$is('copied', 'hello', file_get_contents($junk));
$is('longer than it said', 'pack', $why(fn () => Pack::copy($two, Pack::open($two)->extras['a']['at'], 3, $junk)));

// Thunderstore
$is('bundle', ['Mod.dll', 'icon.png', 'sub/a.txt'], (function () use ($make) {
    $names = array_keys(Bundle::entries($make([], ['plugins/Mod.dll' => 'x', 'icon.png' => 'x', 'BepInEx\\plugins\\sub\\a.txt' => 'x'])));
    sort($names);

    return array_values(array_diff($names, ['modrinth.index.json']));
})());
$is('bundle with patchers', 'byhand', $why(fn () => Bundle::entries($make([], ['patchers/x.dll' => 'x']))));
$is('bundle with one name twice', 'twice', $why(fn () => Bundle::entries($make([], ['Mod.dll' => 'x', 'plugins/mod.DLL' => 'x']))));
$is('bundle outside', 'pack_path', $why(fn () => Bundle::entries($make([], ['plugins/../../x.dll' => 'x']))));

// Wings follows redirects without asking, so it only gets an address that has none left, at a place we know
$known = ['cdn.modrinth.com', 'github.com'];
$to = fn (string $where) => Http::response('', 302, ['Location' => $where]);
Http::preventStrayRequests();
Http::fake([
    'cdn.modrinth.com/straight' => Http::response(''), 'cdn.modrinth.com/moved' => $to('/straight'), 'cdn.modrinth.com/round' => $to('/round'),
    'cdn.modrinth.com/inside' => $to('https://169.254.169.254/latest'), 'cdn.modrinth.com/plain' => $to('http://cdn.modrinth.com/straight'), 'cdn.modrinth.com/port' => $to('https://cdn.modrinth.com:8443/straight'),
    'cdn.modrinth.com/away' => $to('https://example.com/file'), 'example.com/file' => Http::response(''), 'cdn.modrinth.com/gone' => Http::response('', 404),
    // An answer of Thunderstore that wants to be more than a version
    'thunderstore.io/api/cyberstorm/listing/valheim/Unit/Test/' => Http::response(['description' => 'x', 'latest_version_number' => '1.0.0/../../../../secret?x=']),
    'thunderstore.io/api/cyberstorm/package/Unit/Test/versions/' => Http::response([['version_number' => '../1', 'datetime_created' => '2026-01-01', 'download_count' => 1], ['version_number' => '1.2.3', 'datetime_created' => '2026-01-01', 'download_count' => 1]]),
]);
$is('no redirect', 'https://cdn.modrinth.com/straight', Outside::last('https://cdn.modrinth.com/straight', $known));
$is('the last address', 'https://cdn.modrinth.com/straight', Outside::last('https://cdn.modrinth.com/moved', $known));
foreach (['round', 'inside', 'plain', 'port', 'away', 'gone'] as $way) {
    $is("node gets nothing: $way", null, Outside::last("https://cdn.modrinth.com/$way", $known));
}
Cache::forget('market:wait:thunderstore');
$odd = new Market\Sources\Thunderstore;
$valheim = Setup::settle(['software' => 'valheim', 'game' => null, 'world' => 'world', 'why' => [], 'plugins' => '']);
$is('odd version of a project', '', $odd->project('Unit-Test')['body']['text']);
$is('odd versions left out', ['1.2.3'], array_column($odd->versions('Unit-Test', $valheim, 'mod', false), 'number'));
$is('nothing odd was asked', [], array_values(array_filter(Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all(), fn (string $url): bool => str_contains($url, 'secret') || str_contains($url, '..'))));

// CurseForge cannot be asked without a key, so its answers are pretended here, in the shape its documentation names.
Extensions::settings('market');
Http::preventStrayRequests();
Http::fake(fn (Sent $sent) => Http::response(['data' => [['id' => 238222, 'name' => 'Pretended', 'slug' => 'pretended', 'summary' => 'x', 'downloadCount' => 5, 'dateModified' => '2025-01-01T00:00:00Z', 'dateReleased' => '2025-01-01T00:00:00Z', 'classId' => 6, 'authors' => [['name' => 'me']], 'logo' => ['thumbnailUrl' => 'https://media.forgecdn.net/a.png'], 'links' => ['websiteUrl' => 'https://www.curseforge.com/minecraft/mc-mods/pretended'], 'categories' => [], 'allowModDistribution' => false, 'latestFilesIndexes' => [['gameVersion' => '1.20.1', 'modLoader' => 4]]]], 'pagination' => ['index' => 0, 'pageSize' => 20, 'resultCount' => 1, 'totalCount' => 1]]));
$hits = (new Market\Sources\CurseForge)->search($chosen, 'mod', ['q' => 'unit-test', 'sort' => 'downloads', 'tag' => '', 'fitting' => true, 'page' => 1])['hits'];
$is('curseforge', ['Pretended', '238222', true], [$hits[0]['title'], (string) $hits[0]['id'], $hits[0]['away']]);

// A pack of CurseForge: its list holds only numbers. A free mod, one its maker keeps, one only for players, a resource pack, one that is gone.
$curseFile = fn (int $id, int $mod, string $name, ?string $url, array $games = ['1.20.1', 'Forge']): array => ['id' => $id, 'modId' => $mod, 'displayName' => $name, 'fileName' => $name, 'fileDate' => '2025-01-01T00:00:00Z', 'fileLength' => 10, 'downloadUrl' => $url, 'gameVersions' => $games, 'hashes' => [['value' => str_repeat('A', 40), 'algo' => 1]], 'dependencies' => []];
$free = 'https://edge.forgecdn.net/files/1/1/free.jar';
$usual = Cache::getDefaultDriver();
Cache::setDefaultDriver('array');
Http::swap(new Illuminate\Http\Client\Factory);
Http::fake(function (Sent $sent) use ($curseFile, &$free) {
    $about = fn (int $id, string $name, int $class): array => ['id' => $id, 'name' => $name, 'classId' => $class, 'links' => ['websiteUrl' => "https://www.curseforge.com/minecraft/mc-mods/$id"]];

    return Http::response(['data' => match (true) {
        str_ends_with($sent->url(), '/v1/mods/files') => [$curseFile(11, 1, 'free.jar', $free), $curseFile(12, 2, 'kept.jar', null), $curseFile(13, 3, 'players.jar', 'https://edge.forgecdn.net/files/1/3/players.jar', ['1.20.1', 'Client']), $curseFile(14, 4, 'looks.zip', 'https://edge.forgecdn.net/files/1/4/looks.zip')],
        str_ends_with($sent->url(), '/v1/mods') => [$about(1, 'Free', 6), $about(2, 'Kept', 6), $about(3, 'Players', 6), $about(4, 'Looks', 12), $about(5, 'Gone', 6)],
        default => [],
    }]);
});
$curse = function (array $about = []): string {
    $path = tempnam(sys_get_temp_dir(), 'curse');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('manifest.json', json_encode($about + ['manifestType' => 'minecraftModpack', 'name' => 'Curse', 'version' => '3', 'overrides' => 'overrides', 'minecraft' => ['version' => '1.20.1', 'modLoaders' => [['id' => 'forge-47.2.0', 'primary' => true]]],
        'files' => array_map(fn (int $at): array => ['projectID' => $at, 'fileID' => 10 + $at, 'required' => true], [1, 2, 3, 4, 5])]));
    $zip->addFromString('overrides/config/a.toml', 'x');
    $zip->close();

    return $path;
};
$pack = Pack::open($curse());
$is('curse pack', ['Curse', '3', '1.20.1', 'forge', '47.2.0', ['mods/free.jar'], ['players.jar', 'looks.zip'], ['config/a.toml']], [$pack->name, $pack->number, $pack->game, $pack->loader, $pack->loaderVersion, array_column($pack->files, 'path'), $pack->skipped, array_keys($pack->extras)]);
$is('what its makers keep is a link', [['name' => 'kept.jar', 'link' => 'https://www.curseforge.com/minecraft/mc-mods/2/files/12'], ['name' => 'Gone', 'link' => 'https://www.curseforge.com/projects/5']], $pack->byhand);
$is('neoforge of curse', ['neoforge', '21.1.100'], (fn (Pack $one): array => [$one->loader, $one->loaderVersion])(Pack::open($curse(['minecraft' => ['version' => '1.21.1', 'modLoaders' => [['id' => 'neoforge-21.1.100', 'primary' => true]]]]))));
$side = tempnam(sys_get_temp_dir(), 'side');
$zip = new ZipArchive;
$zip->open($side, ZipArchive::OVERWRITE);
foreach (['Server/mods/kept.jar', 'Server/mods/free.jar', 'Server/config/a.toml', 'Server/start.sh', 'Server/forge-installer.jar', 'Server/libraries/x/y.jar', 'Server/eula.txt', 'readme.txt'] as $name) {
    $zip->addFromString($name, 'x');
}
$zip->close();
$pack = Pack::open($curse(), $side);
$is('the pack for servers of its makers', [[], ['mods/kept.jar', 'mods/free.jar', 'config/a.toml', 'eula.txt'], []], [$pack->files, array_keys($pack->extras), $pack->byhand]);
foreach (['another host' => 'https://evil.example/free.jar', 'a name in the host' => 'https://edge.forgecdn.net.evil.example/free.jar'] as $name => $free) {
    Cache::purge('array'); // a new memory of this test alone
    $is("a mod from $name", 'pack_source', $why(fn () => Pack::open($curse())));
}
$is('not a pack', 'pack', $why(fn () => Pack::open($curse(['manifestType' => 'x']))));
Cache::setDefaultDriver($usual);


// Resource packs put together: the higher one wins, lists are joined, tricks in an archive are refused.
$folder = sys_get_temp_dir().'/merge'.getmypid();
mkdir($folder);
$packed = function (string $name, array $files) use ($folder): string {
    $zip = new ZipArchive;
    $zip->open("$folder/$name", ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $path => $text) { $zip->addFromString($path, is_array($text) ? json_encode($text) : $text); }
    $zip->close();

    return "$folder/$name";
};
$mcmeta = fn (int $format, array $more = []): array => ['pack' => ['pack_format' => $format, 'description' => 'x'] + $more];
$top = $packed('top.zip', ['pack.mcmeta' => $mcmeta(34, ['supported_formats' => [34, 46]]), 'assets/minecraft/textures/block/stone.png' => 'top', 'assets/minecraft/lang/en_us.json' => ['a' => 'top', 'b' => 'top'],
    'assets/minecraft/font/default.json' => ['providers' => [['type' => 'one']]], 'assets/minecraft/models/item/stick.json' => ['parent' => 'p', 'overrides' => [['model' => 'top']]], 'readme.txt' => 'no', 'data/x.json' => '{}', '../evil.png' => 'no', 'assets/../../evil.png' => 'no']);
$low = $packed('low.zip', ['pack.mcmeta' => $mcmeta(15), 'assets/minecraft/textures/block/stone.png' => 'low', 'assets/minecraft/textures/block/dirt.png' => 'low', 'assets/minecraft/lang/en_us.json' => ['b' => 'low', 'c' => 'low'],
    'assets/minecraft/font/default.json' => ['providers' => [['type' => 'two'], ['type' => 'one']]], 'assets/minecraft/models/item/stick.json' => ['overrides' => [['model' => 'low']]], 'pack.png' => 'p']);
$made = Merger::make([$top, $low], "$folder/out.zip", 'Both');
$zip = new ZipArchive;
$zip->open("$folder/out.zip");
$in = array_map(fn (int $at): string => $zip->getNameIndex($at), range(0, $zip->numFiles - 1));
sort($in);
$json = fn (string $path): mixed => json_decode((string) $zip->getFromName($path), true);
$is('merged: what is in it', ['assets/minecraft/font/default.json', 'assets/minecraft/lang/en_us.json', 'assets/minecraft/models/item/stick.json', 'assets/minecraft/textures/block/dirt.png', 'assets/minecraft/textures/block/stone.png', 'pack.mcmeta', 'pack.png'], $in);
$is('merged: the higher one wins', ['top', 'low'], [$zip->getFromName('assets/minecraft/textures/block/stone.png'), $zip->getFromName('assets/minecraft/textures/block/dirt.png')]);
$words = $json('assets/minecraft/lang/en_us.json');
ksort($words);
$is('merged: words', ['a' => 'top', 'b' => 'top', 'c' => 'low'], $words);
$is('merged: letters', [['type' => 'one'], ['type' => 'two']], $json('assets/minecraft/font/default.json')['providers']);
$is('merged: looks of an item, the last one counts', [['model' => 'low'], ['model' => 'top']], $json('assets/minecraft/models/item/stick.json')['overrides']);
$is('merged: formats', ['min_inclusive' => 15, 'max_inclusive' => 46], $json('pack.mcmeta')['pack']['supported_formats']);
$zip->close();
$is('merged: the same again is the same file', $made['sha1'], Merger::make([$top, $low], "$folder/again.zip", 'Both')['sha1']);
$is('merged: the other order is another one', false, $made['sha1'] === Merger::make([$low, $top], "$folder/other.zip", 'Both')['sha1']);
$is('merged: no pack', 'merge_pack', $why(fn () => Merger::make([$packed('none.zip', ['a' => 'b'])], "$folder/x.zip", '')));
file_put_contents("$folder/text.zip", 'hello');
$is('merged: no archive', 'merge_pack', $why(fn () => Merger::make(["$folder/text.zip"], "$folder/x.zip", '')));
$is('merged: nothing is left behind', [], glob("$folder/*.part*"));
Illuminate\Support\Facades\File::deleteDirectory($folder);

$is('mods only players need', ['modrinth' => ['a' => true, 'b' => false], 'curseforge' => ['7' => true]], Tags::read(['mods' => [
    ['modrinth_id' => 'A', 'curseforge_id' => 7, 'correct_tags' => ['server' => 'unsupported']], ['modrinth_id' => 'b', 'curseforge_id' => null, 'correct_tags' => ['server' => 'optional']], ['modrinth_id' => 'c', 'correct_tags' => ['server' => 'x']], 'x', ['modrinth_id' => ['d']],
]]));
$is('no list', ['modrinth' => [], 'curseforge' => []], Tags::read(['mods' => 'x']));
$is('what the console said', ['Error: bad'], Since::said(["\e[31mError: bad\e[0m", 'hello', 'at a.b.C(D.java:1)']));

foreach (glob(sys_get_temp_dir().'/pack*') as $left) {
    @unlink($left);
}
echo $bad ? "$bad of $count wrong\n" : "$count fine\n";
exit($bad ? 1 : 0);
