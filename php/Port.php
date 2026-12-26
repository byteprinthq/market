<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Allocations\AssignsAllocations;
use Pterodactyl\Contracts\Allocations\UnassignsAllocations;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** A second port for a server. A new one comes only the way the panel gives one: with its switch, its limit and its right. */
final class Port
{
    /** @return Collection<int, Allocation> every port besides the main one */
    public static function own(Server $server): Collection
    {
        return Allocation::query()->where('server_id', $server->id)->whereKeyNot($server->allocation_id)->orderBy('port')->get()->keyBy('id');
    }

    /** Why nobody gets a new one here. @return 'right'|'off'|'limit'|null */
    public static function closed(Server $server, ?User $user): ?string
    {
        return match (true) {
            ! config('pterodactyl.client_features.allocations.enabled') => 'off',
            Allocation::query()->where('server_id', $server->id)->count() >= (int) $server->allocation_limit => 'limit',
            ! $user?->can('allocation.create', $server) => 'right',
            default => null,
        };
    }

    public static function get(Server $server, string $note): Allocation
    {
        try {
            $port = app(AssignsAllocations::class)->assign($server);
        } catch (DisplayException) {
            throw new Trouble('port_none');
        }
        $port->update(['notes' => $note]);

        return $port;
    }

    /** False: the panel does not let it go, so it stays with the server. */
    public static function release(Server $server, int $id): bool
    {
        $port = Allocation::query()->where('server_id', $server->id)->whereKeyNot($server->allocation_id)->find($id);
        if ($port === null) {
            return true;
        }
        try {
            app(UnassignsAllocations::class)->unassign($server, $port);

            return true;
        } catch (DisplayException) {
            return false;
        }
    }

    /** The very same port again, for the way back. */
    public static function again(Server $server, int $id, ?string $note): void
    {
        DB::transaction(function () use ($server, $id, $note): void {
            $port = Allocation::query()->whereKey($id)->where('node_id', $server->node_id)->lockForUpdate()->first();
            if ($port?->server_id === $server->id) {
                return;
            }
            if ($port === null || $port->server_id !== null) {
                throw new Trouble('port_taken', ['port' => $port->port ?? 0]);
            }
            if ($server->allocations()->lockForUpdate()->count() >= (int) $server->allocation_limit) {
                throw new Trouble('port_none');
            }
            $port->update(['server_id' => $server->id, 'notes' => $note]);
            Activity::event('server:allocation.create')->subject($server, $port)->property('allocation', $port->toString())->log();
        });
    }

    /** What people type in: the name the owner gave the address, or the address itself. */
    public static function host(Allocation $port): string
    {
        return $port->ip_alias ?: $port->ip;
    }

    /**
     * What Geyser tells a game to connect to. In a container it only sees its inner address; empty lets it ask a STUN server.
     *
     * @return list<string>
     */
    public static function told(Allocation $port): array
    {
        $all = [];
        $write = fn (string $host): string => (str_contains($host, ':') ? "[$host]" : $host).":{$port->port}";
        if (Bedrock::usable($port->ip)) {
            $all[] = $write($port->ip);
        }
        $name = strtolower((string) $port->ip_alias);
        // Behind a router the name leads to the outside. One that cannot be looked up would keep Geyser from starting its port.
        if ($name !== '' && $name !== $port->ip && ! Outside::isPublic($port->ip)) {
            if (filter_var($name, FILTER_VALIDATE_IP) ? Bedrock::usable($name) : (preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $name) && (@dns_get_record($name, DNS_A | DNS_AAAA) ?: []) !== [])) {
                $all[] = $write($name);
            }
        }

        return $all;
    }
}
