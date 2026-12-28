<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Market\Sources\Sources;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class MergedController
{
    /** The games of the players fetch it. They have no account here: the address is the key, and it names nothing but this file. */
    public function __invoke(string $uuid): BinaryFileResponse
    {
        abort_unless(Merged::may() && Merged::query()->where('uuid', $uuid)->exists() && is_file(Merged::file($uuid)), 404);

        return new BinaryFileResponse(Merged::file($uuid), 200, ['Content-Type' => 'application/zip', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'view');

        return new JsonResponse(self::said($server));
    }

    /** @return array<string, mixed> */
    private static function said(Server $server): array
    {
        $now = Merged::current($server);
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return ['packs' => $now === null ? [] : $now->packs, 'url' => $now === null ? null : Merged::address($now->uuid), 'sha1' => $now?->sha1, 'size' => $now?->size, 'may' => Merged::may(), 'most' => intdiv(Merged::most(), 1024 * 1024),
            // An address of the inside: only who plays there could fetch it.
            'inside' => $host === 'localhost' || ! str_contains($host, '.') || (filter_var($host, FILTER_VALIDATE_IP) !== false && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)];
    }

    public function make(Request $request, Server $server): JsonResponse
    {
        Guard::let($request, $server, 'install');
        abort_unless(Merged::may(), 403);
        $want = $request->validate([
            'packs' => ['required', 'array', 'list', 'min:1', 'max:'.Merged::MOST], 'packs.*.source' => ['required', 'string', Rule::in(['modrinth', 'curseforge'])],
            'packs.*.project' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][\w.-]*$/D'], 'packs.*.version' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9][\w.+ -]*$/D'],
        ])['packs'];
        Change::free($server);
        $setup = Setup::of($server);
        if (! $setup->can('resourcepack')) {
            throw new Trouble('kind');
        }
        $packs = [];
        $size = 0;
        foreach ($want as $one) {
            Limits::check($server, $one['source'], 'resourcepack');
            $from = Sources::get($one['source']);
            $about = $from->project($one['project']);
            if (Sources::blocked($about)) {
                throw new Trouble('blocked', ['name' => $about['title']], 403);
            }
            $id = $one['version'] ?? Shelf::best($from->versions($about['id'], $setup, 'resourcepack', true))['id'] ?? throw new Trouble('gone', ['name' => $about['title']]);
            $version = $from->version($about['id'], $id, $setup, 'resourcepack');
            if ($version['away'] !== null || $version['file'] === null || ! str_ends_with(strtolower($version['file']['name']), '.zip') || $version['file']['sums'] === []) {
                throw new Trouble('merge_away', ['name' => $about['title']]);
            }
            Limits::size($server, (int) $version['file']['size'], $about['title']);
            $size += $version['file']['size'];
            $packs[$one['source'].':'.$about['id']] = ['source' => $one['source'], 'project' => $about['id'], 'version' => $version['id'], 'title' => $about['title'], 'number' => $version['number'], 'url' => $version['file']['url'], 'sums' => $version['file']['sums']];
        }
        if ($size > Merged::most()) {
            throw new Trouble('merge_most', ['mb' => intdiv(Merged::most(), 1024 * 1024)]);
        }
        $packs = array_values($packs);
        $names = array_map(fn (array $one): string => $one['title'].' '.$one['number'], $packs);
        $title = $packs[0]['title'].(count($packs) > 1 ? ' +'.(count($packs) - 1) : '');
        $change = Change::begin($server, $request->user(), 'stack', ['title' => $title, 'names' => $names], [
            ['act' => 'merge', 'path' => '', 'data' => ['packs' => $packs]],
            ['act' => 'lines', 'path' => 'server.properties', 'data' => ['set' => ['resource-pack' => '', 'resource-pack-sha1' => '', 'resource-pack-id' => null], 'title' => $title, 'merged' => true]],
        ]);
        Activity::event('market:stack')->subject($server)->property(['names' => implode(', ', $names)])->log();

        return new JsonResponse(BrowseController::show($change->refresh(), $server, $request), 202);
    }
}
