<?php

// The sentences the server answers with are in the language of who asks: the panel sets no language for its API by itself.
// Inside a test panel with the extension installed: php language.php (needs one installed server; the database is rolled back).
declare(strict_types=1);

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});
Illuminate\Support\Facades\DB::beginTransaction();
$admin = Pterodactyl\Models\User::query()->where('root_admin', true)->firstOrFail();
$say = function (string $language, string $why, array $values) use ($app, $admin): string {
    $admin->forceFill(['language' => $language])->save();
    app()->setLocale('en');
    $request = Illuminate\Http\Request::create('/');
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($admin);

    return (new Market\Trouble($why, $values))->render()->getData(true)['errors'][0]['detail'];
};
$wrong = 0;
$cases = ['kind' => [], 'byhand' => [], 'busy' => ['name' => 'Modrinth', 'wait' => 5]];
foreach ($cases as $why => $values) {
    [$en, $ar, $de] = [$say('en', $why, $values), $say('ar', $why, $values), $say('de', $why, $values)];
    $right = preg_match('/\p{Arabic}/u', $ar) === 1 && $de !== $en && ! str_contains($en, 'ext-');
    $wrong += $right ? 0 : 1;
    echo $right ? 'right' : 'WRONG', " $why: en \"$en\" | ar \"$ar\" | de \"$de\"\n";
}
Illuminate\Support\Facades\DB::rollBack();
echo count($cases), " asked, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
