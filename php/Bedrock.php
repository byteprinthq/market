<?php

declare(strict_types=1);

namespace Market;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * Asks a port the question a Bedrock game asks first since it plays over NetherNet: GET /v1/join.
 * Page: github.com/Mojang/bedrock-protocol-docs, NetherNetOnboardingGuide.md, chapter 4.
 * It goes over TCP. Playing itself needs UDP on the same port, and that cannot be asked without signing in as a player.
 */
final class Bedrock
{
    /** @return array{version: string, name: string, players: int, most: int}|null null: nobody there, or something else */
    public static function ask(Server $server, Allocation $port): ?array
    {
        foreach (self::places($server, $port) as $address) {
            $sink = new Capped(Utils::streamFor(Utils::tryFopen('php://temp', 'r+b')), 65536);
            try {
                $host = str_contains($address, ':') ? "[$address]" : $address;
                $said = Http::timeout(4)->connectTimeout(3)->withOptions(['allow_redirects' => false, 'proxy' => '', 'sink' => $sink])->get("http://$host:{$port->port}/v1/join");
                $found = $said->successful() ? self::read($said->body()) : null;
            } catch (Throwable) {
                $found = null;
            } finally {
                $sink->close();
            }
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return array{version: string, name: string, players: int, most: int}|null */
    public static function read(string $text): ?array
    {
        $said = json_decode($text, true, 8);
        if (! is_array($said) || ! is_int($said['protocol'] ?? null) || ! is_string($said['version'] ?? null) || ! preg_match('/^[\w.+-]{1,32}$/D', $said['version'])) {
            return null;
        }
        $word = is_string($said['name'] ?? null) ? $said['name'] : '';
        $word = (string) preg_replace(['/\x{00A7}./u', '/[\p{C}\x{200E}\x{200F}]+/u'], ['', ' '], mb_scrub($word));

        return ['version' => $said['version'], 'name' => mb_substr(trim($word, " \""), 0, 80), 'players' => max(0, (int) ($said['players'] ?? 0)), 'most' => max(0, (int) ($said['maxPlayers'] ?? 0))];
    }

    /** Only the place the owner of the panel gave this server; the panel's own machine is never meant by 127.0.0.1. @return list<string> */
    private static function places(Server $server, Allocation $port): array
    {
        $found = [];
        if (self::usable($port->ip)) {
            $found[] = $port->ip;
        } else {
            $node = (string) $server->node->fqdn;
            $address = filter_var($node, FILTER_VALIDATE_IP) ? $node : (preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/iD', $node) ? gethostbyname($node) : '');
            if (filter_var($address, FILTER_VALIDATE_IP) && self::usable($address)) {
                $found[] = $address;
            }
        }

        return $found;
    }

    /** An address other machines can reach: not this machine itself, and not "all of them". */
    public static function usable(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP) !== false && preg_match('/^(127\.|0\.|::1?$|169\.254\.|fe80:)/i', $address) !== 1;
    }
}
