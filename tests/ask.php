<?php

// Shared by the tests that need a panel: asks its routes like a browser would, and makes a server of its own.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Models\{Allocation, Egg, Server, User};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->instance('request', Request::create('/'));
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});

/** @return array{int, mixed} */
function ask(?User $user, Server $server, string $method, string $path, array $data = []): array
{
    global $app, $kernel;
    $get = $method === 'GET';
    $request = Request::create('/api/client/servers/'.$server->uuid.'/extensions/market'.$path, $method, $get ? $data : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $get ? null : json_encode($data));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh() ?? $user);
    }
    $answer = $kernel->handle($request);

    return [$answer->getStatusCode(), json_decode($answer->getContent(), true)];
}

$count = $bad = 0;
function is(string $name, mixed $want, mixed $got): void
{
    global $count, $bad;
    $count++;
    if ($want !== $got) {
        $bad++;
        echo "WRONG $name\n  want ".json_encode($want, 320)."\n  got  ".mb_substr((string) json_encode($got, 320), 0, 900)."\n";
    }
}

function own(string $name): Server
{
    if ($there = Server::query()->where('name', $name)->first()) {
        return $there;
    }
    $server = app(CreatesServers::class)->create(['name' => $name, 'description' => 'Made by the tests of Market', 'owner_id' => User::query()->where('root_admin', true)->value('id'), 'egg_id' => Egg::query()->where('name', 'Test game')->value('id'), 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
        'memory' => 256, 'swap' => 0, 'disk' => 1500, 'io' => 500, 'cpu' => 100, 'database_limit' => 0, 'allocation_limit' => 0, 'backup_limit' => 2, 'allocation_id' => Allocation::query()->whereNull('server_id')->value('id')]);
    for ($i = 0; $i < 60 && $server->fresh()->status !== null; $i++) {
        sleep(1);
    }

    return $server->fresh();
}

/** Waits until a change is no longer under way. */
function settled(User $user, Server $server, array $said, int $seconds = 180): array
{
    for ($end = time() + $seconds; time() < $end; usleep(400000)) {
        [, $now] = ask($user, $server, 'GET', "/changes/{$said['id']}");
        if (! in_array($now['status'], ['reading', 'waiting', 'running', 'undoing'], true)) {
            return $now;
        }
    }

    return $now;
}

function finish(): never
{
    global $count, $bad;
    echo $bad ? "$bad of $count wrong\n" : "$count fine\n";
    exit($bad ? 1 : 0);
}
