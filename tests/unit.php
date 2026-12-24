<?php

// What parses and calculates. Inside a panel with Market installed: php unit.php
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Market\{Ask, Bundle, Change, Jar, Names, Outside, Pack, Page, Properties, Setup, Trouble};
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
$is('pack', ['T', '1.20.1', 'fabric', '0.16.0', 1, 1, ['config/x.txt']], [$pack->name, $pack->game, $pack->loader, $pack->loaderVersion, count($pack->files), $pack->skipped, array_keys($pack->extras)]);
$is('server side wins', 4, $pack->extras['config/x.txt']['size']);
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
ftruncate($big, 1048576 * 101);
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

foreach (glob(sys_get_temp_dir().'/pack*') as $left) {
    @unlink($left);
}
echo $bad ? "$bad of $count wrong\n" : "$count fine\n";
exit($bad ? 1 : 0);
