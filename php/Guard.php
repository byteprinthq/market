<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What a person needs: the right for Market and the right for what Market then does with the files. */
final class Guard
{
    private const array RIGHTS = [
        'view' => ['ext.market.view', 'file.read'],
        'install' => ['ext.market.view', 'ext.market.install', 'file.read', 'file.create', 'file.update'],
        'manage' => ['ext.market.view', 'ext.market.manage', 'file.read', 'file.update', 'file.delete'],
        'packs' => ['ext.market.view', 'ext.market.packs', 'file.read', 'file.create', 'file.update', 'file.delete'],
        'crossplay' => ['ext.market.view', 'ext.market.crossplay', 'file.read', 'file.create', 'file.update', 'file.delete'],
    ];

    /** Which right a change needs, to take it back or to go on with it. */
    private const array KINDS = ['install' => 'install', 'update' => 'install', 'remove' => 'manage', 'switch' => 'manage', 'pack' => 'packs', 'crossplay' => 'crossplay', 'uncross' => 'crossplay', 'stack' => 'install', 'addons' => 'install', 'addon_set' => 'manage', 'addon_remove' => 'manage', 'unpack' => 'packs'];

    public static function can(Request $request, Server $server, string $what): bool
    {
        return self::allows($request->user(), $server, $what);
    }

    public static function allows(?User $user, Server $server, string $what): bool
    {
        return array_all(self::RIGHTS[$what], fn (string $right): bool => (bool) $user?->can($right, $server));
    }

    public static function let(Request $request, Server $server, string $what): void
    {
        abort_unless(self::can($request, $server, $what), 403);
        abort_unless(Setup::concerns($server), 404);
    }

    public static function forKind(string $kind): string
    {
        return self::KINDS[$kind] ?? 'packs';
    }
}
