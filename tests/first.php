<?php

// The first answer of the page and its pictures: everything in one go, nothing somebody may not see, and nothing old after a change. Needs a node; the sources are pretended.
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Http};
use Illuminate\Support\Str;
use Market\{Ask, Known, Page, Setup, Thumbs, Trouble};
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Models\{Subuser, User};

require __DIR__.'/ask.php';
// Its own memory: what is pretended here must never be shown to the people of this panel.
config(['cache.default' => 'array']);
Cache::clearResolvedInstances();
$admin = User::query()->where('root_admin', true)->first();
$server = own('Market first');
Setup::choose($server, 'paper', '1.21.4');
$mark = strtolower(Str::random(8));

$paint = function (int $side, string $kind = 'png'): string {
    $one = imagecreatetruecolor($side, $side);
    ob_start();
    ('image'.$kind)($one);

    return (string) ob_get_clean();
};
$asked = [];
$total = 7;
Http::fake(function (Sent $sent) use (&$asked, &$total, $paint, $mark) {
    $url = $sent->url();
    if (! str_ends_with((string) parse_url($url, PHP_URL_HOST), 'modrinth.com')) {
        return null; // the node answers for itself
    }
    $asked[] = $url;

    return match (true) {
        str_contains($url, '/tag/category') => Http::response([['name' => 'economy', 'project_type' => 'mod', 'header' => 'categories']]),
        str_contains($url, '/v2/search') => Http::response(['hits' => [['project_id' => 'AAAA', 'slug' => 'aaaa', 'title' => 'A', 'description' => '', 'icon_url' => "https://cdn.modrinth.com/$mark/a.png", 'author' => 'x', 'downloads' => 1, 'date_modified' => '2025-01-01T00:00:00Z', 'categories' => ['paper'], 'versions' => ['1.21.4']]], 'total_hits' => $total]),
        str_ends_with($url, '.png') => Http::response($paint(300)),
        str_ends_with($url, 'huge') => Http::response($paint(3000, 'gif')),
        str_ends_with($url, '.svg') => Http::response('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'),
        str_ends_with($url, '.html') => Http::response('<html><script>alert(1)</script></html>'),
        str_ends_with($url, 'away') => Http::response('', 302, ['Location' => 'https://cdn.modrinth.com/x.png']),
        default => Http::response('', 404),
    };
});
$place = ['type' => 'plugin', 'source' => 'modrinth', 'tag' => $mark];

[$code, $start] = ask($admin, $server, 'GET', '/', $place);
is('the page stands', 200, $code);
is('a source nobody asked yet is not waited for', [null, false], [$start['first']['found'], (bool) array_filter($asked, fn (string $url): bool => str_contains($url, '/v2/search'))]);
is('what it would ask', ['source' => 'modrinth', 'type' => 'plugin', 'q' => '', 'sort' => 'relevance', 'tag' => $mark, 'game' => '', 'loader' => '', 'fitting' => 1, 'both' => 0, 'page' => 1], $start['first']['ask']);
[$code, $list] = ask($admin, $server, 'GET', '/search', $start['first']['ask']);
is('the list by itself', [200, 7], [$code, $list['total']]);
is('the subjects by themselves', ['economy'], ask($admin, $server, 'GET', '/filters', ['source' => 'modrinth', 'type' => 'plugin'])[1]['tags']);
[, $start] = ask($admin, $server, 'GET', '/', $place);
is('the same list with the page', $list, $start['first']['found']);
is('its subjects too', ['relevance', ['economy']], [$start['first']['filters']['sorts'][0], $start['first']['filters']['tags']]);
foreach (['tab' => 'installed', 'project' => 'AAAA'] as $name => $value) {
    is("no list for $name", null, ask($admin, $server, 'GET', '/', [$name => $value])[1]['first']);
}
foreach ([['sort' => 'x'], ['page' => 0], ['tag' => 'a"]'], ['q' => str_repeat('x', 200)], ['q' => ['x']], ['all' => 'x']] as $wrong) {
    [$code, $said] = ask($admin, $server, 'GET', '/', $wrong);
    is('wrong input leaves the page standing '.json_encode($wrong), [200, null], [$code, $said['first']]);
}
is('another kind than there is', 'plugin', ask($admin, $server, 'GET', '/', ['type' => 'nothing', 'source' => 'nowhere'])[1]['first']['ask']['type']);

// What is installed is read anew each time and only of this server
Known::keep($server->id, 'plugins/a.jar', ['size' => 1, 'modified' => 'x', 'sha1' => str_repeat('1', 40), 'origin' => ['source' => 'modrinth', 'project' => 'AAAA', 'number' => '9.9']]);
is('installed at once', '9.9', ask($admin, $server, 'GET', '/', $place)[1]['first']['found']['hits'][0]['here']);
$other = Pterodactyl\Models\Server::query()->where('name', 'Survival')->first() ?? Pterodactyl\Models\Server::query()->whereKeyNot($server->id)->firstOrFail();
$chosen = Pterodactyl\Facades\Extensions::settings('market')->forServer($other)->get('setup', []);
$found = ask($admin, $other, 'GET', '/', $place)[1]['first']['found'] ?? null;
is('not on another server', null, $found['hits'][0]['here'] ?? null);

// The server becomes something else: said at once by the page that changed it, and noticed by the list of what is installed
$seen = $start['seen'];
is('both say the same', $seen, ask($admin, $server, 'GET', '/installed')[1]['setup']);
ask($admin, $server, 'PUT', '/setup', ['software' => 'fabric', 'game' => '1.21.4']);
$now = ask($admin, $server, 'GET', '/')[1];
is('another software at once', ['fabric', true, 'mod'], [$now['setup']['software'], $now['seen'] !== $seen, $now['first']['ask']['type']]);
ask($admin, $server, 'PUT', '/setup', ['software' => 'paper', 'game' => '1.21.4']);
Cache::put("market:setup-before:{$server->id}", ['software' => 'fabric', 'game' => '1.20.1', 'world' => 'world', 'why' => [], 'plugins' => ''], 600);
Pterodactyl\Facades\Extensions::settings('market')->forServer($server)->set('setup', []);
Cache::forget("market:setup:{$server->id}");
$old = ask($admin, $server, 'GET', '/')[1];
$new = ask($admin, $server, 'GET', '/installed')[1];
is('the list looks anew', [true, true], [$old['setup']['software'] === 'fabric', $old['seen'] !== $new['setup']]);
is('then the page knows as well', $new['setup'], ask($admin, $server, 'GET', '/')[1]['seen']);
ask($admin, $server, 'PUT', '/setup', ['software' => 'paper', 'game' => '1.21.4']);

// Rights are the same for the whole answer
User::query()->where('username', 'market-first')->delete(); // of a run that broke off
$person = User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => 'market-first', 'email' => 'market-first@example.test', 'name_first' => 'M', 'name_last' => 'F', 'password' => bcrypt(Str::random(30)), 'language' => 'en', 'root_admin' => false]);
$guest = Subuser::query()->forceCreate(['user_id' => $person->id, 'server_id' => $server->id, 'permissions' => ['file.read']]);
is('without the right nothing', [403, null], [($said = ask($person, $server, 'GET', '/', $place))[0], $said[1]['first'] ?? null]);
$guest->update(['permissions' => ['ext.market.view', 'file.read']]);
$said = ask($person, $server, 'GET', '/', $place)[1];
is('looking only', [false, false, false, 7], [$said['can']['install'], $said['can']['manage'], $said['can']['packs'], $said['first']['found']['total']]);
is('not another server', 404, ask($person, $other, 'GET', '/', $place)[0]);

// Old answers: shown at once and renewed afterwards, but never where it counts
$url = "https://api.modrinth.com/v2/search?$mark";
$total = 1;
is('asked', 1, Ask::json('modrinth', $url, minutes: 5)['total_hits']);
$key = 'market:ask:'.hash('sha256', $url.'null');
Cache::put($key, ['at' => time() - 400] + Cache::get($key), 600);
$total = 2;
is('old at once', 1, Ask::gently(fn (): array => Ask::json('modrinth', $url, minutes: 5))['total_hits']);
$app->terminate();
is('new behind it', 2, Ask::gently(fn (): array => Ask::json('modrinth', $url, minutes: 5), now: true)['total_hits']);
Cache::put($key, ['at' => time() - 400] + Cache::get($key), 600);
$total = 3;
is('never old where it is installed', 3, Ask::json('modrinth', $url, minutes: 5)['total_hits']);
$why = null;
try {
    Ask::gently(fn (): array => Ask::json('modrinth', "$url-never", minutes: 5), now: true);
} catch (Trouble $trouble) {
    $why = $trouble->why;
}
is('not asked now', 'later', $why);
is('and gentle no longer than that', 3, Ask::json('modrinth', "$url-never", minutes: 5)['total_hits']);

// Pictures in one go. The token of the page against forged requests is the panel's own matter and left out here.
$app->bind(Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, fn () => $app->make(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class));
$pictures = function (?User $user, array $all) use ($app, $kernel): array {
    $request = Request::create('/extensions/market/pictures', 'POST', server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: json_encode(['pictures' => $all]));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $app['auth']->shouldUse('web');
    $user && $app['auth']->guard('web')->setUser($user);
    $answer = $kernel->handle($request);

    return [$answer->getStatusCode(), json_decode($answer->getContent(), true)['pictures'] ?? null];
};
$one = fn (string $name, string $size = 'small'): array => ['of' => $of = "https://cdn.modrinth.com/$mark/$name", 'by' => Page::sign($of), 'size' => $size];
$before = count(glob(Thumbs::folder().'/*') ?: []);
$asked = [];
[$code, $said] = $pictures($admin, [$one('a.png'), $one('b.svg'), $one('c.html'), $one('none'), $one('away'), $one('d.png', 'wide'), $one('huge')]);
is('all at once', 200, $code);
is('one is a file', 1, preg_match('#^/assets/extensions/market/pictures/[0-9a-f]{40}\.webp$#D', (string) $said[0]));
$file = public_path((string) $said[0]);
is('made small', [144, 144, 'image/webp'], [...array_slice(getimagesize($file) ?: [], 0, 2), mime_content_type($file)]);
is('a drawing goes along', true, str_starts_with((string) $said[1], 'data:image/svg+xml;base64,'));
is('a page is no picture', false, $said[2]);
is('one that is not there', false, $said[3]);
is('one that is sent on goes by itself', null, $said[4]);
is('the wide one keeps its size', 300, getimagesize(public_path((string) $said[5]))[0] ?? 0);
is('too many points to unpack', null, $said[6]);
is('nothing half is left', $before + 2, count(array_diff(scandir(Thumbs::folder()), ['.', '..'])));
is('the list names the file now', $said[0], ask($admin, $server, 'GET', '/', $place)[1]['first']['found']['hits'][0]['icon']);
$asked = [];
$pictures($admin, [$one('a.png'), $one('none')]);
is('asked for only once', [], $asked);
is('nobody', 401, $pictures(null, [$one('a.png')])[0]);
is('an address that is not ours', 404, $pictures($admin, [['of' => 'https://cdn.modrinth.com/other.png'] + $one('a.png')])[0]);
is('the signature of another', 404, $pictures($admin, [$one('a.png'), ['by' => Page::sign('x')] + $one('a.png')])[0]);
foreach (['none' => [], 'too many' => array_fill(0, 41, $one('a.png')), 'another size' => [['size' => 'giant'] + $one('a.png')], 'no list' => [['of' => ['x']] + $one('a.png')]] as $name => $wrong) {
    is("wrong pictures: $name", 422, $pictures($admin, $wrong)[0]);
}
foreach ([$said[0], $said[5]] as $made) {
    @unlink(public_path($made));
}
foreach (['a.png', 'b.svg', 'c.html', 'd.png', 'huge'] as $name) {
    @unlink(Market\Originals::path("https://cdn.modrinth.com/$mark/$name"));
}

$guest->delete();
$person->delete();
Pterodactyl\Facades\Extensions::settings('market')->forServer($other)->get('setup', []) === $chosen || is('the other server is as before', true, false);
app(DeletesServers::class)->withForce()->delete($server);
finish();
