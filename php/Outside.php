<?php

declare(strict_types=1);

namespace Market;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Facades\Extensions;

/** Questions to the outside. No address leads back into the owner's own network, not even after being sent on. */
final class Outside
{
    private const int MAX_ANSWER = 16 * 1024 * 1024;

    /** @param array<string, string> $headers */
    public static function get(string $url, array $headers = [], int $seconds = 12, int $limit = self::MAX_ANSWER): Response
    {
        return self::follow('GET', $url, $headers, null, $seconds, new Capped(Utils::streamFor(Utils::tryFopen('php://temp', 'r+b')), $limit));
    }

    /** @param array<string, mixed> $json */
    public static function post(string $url, array $json, array $headers = [], int $seconds = 12): Response
    {
        return self::follow('POST', $url, $headers, $json, $seconds, new Capped(Utils::streamFor(Utils::tryFopen('php://temp', 'r+b')), self::MAX_ANSWER));
    }

    /**
     * Saves an address as a file and returns what arrived: its size and its checksums, counted on the way.
     *
     * @param  list<string>|null  $hosts  only these may be asked first; where they send us on to is checked like everything else
     * @return array{size: int, sha1: string, sha256: string, sha512: string}
     */
    public static function save(string $url, string $path, int $limit, int $seconds, array $headers = [], ?array $hosts = null): array
    {
        if ($hosts !== null && ! in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), $hosts, true)) {
            throw new Trouble('address');
        }
        $sink = new Capped(Utils::streamFor(Utils::tryFopen($path, 'w+b')), $limit);
        try {
            self::follow('GET', $url, $headers, null, $seconds, $sink);

            return $sink->sums();
        } finally {
            $sink->close();
        }
    }

    /**
     * Where an address ends after all its redirects, every one of them checked. Null when it leaves the given hosts or does not say.
     * For Wings: it follows redirects without asking us, so it only ever gets an address that has none left.
     *
     * @param  list<string>  $hosts
     */
    public static function last(string $url, array $hosts, int $seconds = 8): ?string
    {
        $sink = new Capped(Utils::streamFor(Utils::tryFopen('php://temp', 'r+b')), 65536);
        try {
            self::follow('HEAD', $url, ['Accept' => '*/*'], null, $seconds, $sink);
        } catch (Trouble) {
            return null;
        } finally {
            $sink->close();
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), $hosts, true) ? $url : null;
    }

    /**
     * Several small things at the same time, each checked like one alone. Nobody is followed here: what is sent on, or larger than $limit, is null.
     *
     * @param  list<string>  $urls
     * @param  array<string, string>  $headers
     * @return array<string, string|null> what arrived, by address; one that did not come is not in it
     */
    public static function many(array $urls, array $headers, int $seconds, int $limit): array
    {
        $found = [];
        foreach (array_chunk($urls, 20) as $some) {
            $sinks = $hosts = [];
            $answers = Http::pool(function (Pool $pool) use ($some, $headers, $seconds, $limit, &$sinks, &$hosts): void {
                foreach ($some as $url) {
                    try {
                        [$host, $port, $address] = $hosts[strtolower((string) parse_url($url, PHP_URL_HOST))] ??= self::check($url);
                        self::check($url, $address);
                    } catch (Trouble) {
                        continue;
                    }
                    $sinks[$url] = new Capped(Utils::streamFor(Utils::tryFopen('php://temp', 'r+b')), $limit);
                    $pool->as($url)->withHeaders($headers + ['User-Agent' => self::agent()])->timeout($seconds)->connectTimeout(4)
                        ->withOptions(self::options($host, $port, $address, $sinks[$url]))->get($url);
                }
            }, 20);
            foreach ($sinks as $url => $sink) {
                $answer = $answers[$url] ?? null;
                if ($sink->full() || ($answer instanceof Response && $answer->redirect())) {
                    $found[$url] = null;
                } elseif ($answer instanceof Response && $answer->successful()) {
                    $found[$url] = $answer->body();
                }
            }
        }

        return $found;
    }

    /** @return array<string, mixed> */
    private static function options(string $host, int $port, string $address, Capped $sink): array
    {
        return [
            'allow_redirects' => false,
            // The name is not looked up a second time, so it cannot change its mind in between.
            'curl' => [CURLOPT_RESOLVE => ["$host:$port:".(str_contains($address, ':') ? "[$address]" : $address)]],
            'proxy' => '',
            'sink' => $sink,
        ];
    }

    private static function follow(string $method, string &$url, array $headers, ?array $json, int $seconds, Capped $sink): Response
    {
        for ($hop = 0; $hop < 5; $hop++) {
            [$host, $port, $address] = self::check($url);
            try {
                $answer = Http::withHeaders($headers + ['User-Agent' => self::agent(), 'Accept' => 'application/json, */*;q=0.5'])
                    ->timeout($seconds)
                    ->connectTimeout(5)
                    ->withOptions(self::options($host, $port, $address, $sink))
                    ->send($method, $url, $json === null ? [] : ['json' => $json]);
            } catch (ConnectionException) {
                throw new Trouble($sink->full() ? 'large' : 'silent', ['name' => $host]);
            }
            if (! $answer->redirect()) {
                if (! $answer->successful()) {
                    throw new Trouble($answer->status() === 404 ? 'gone' : ($answer->status() === 429 ? 'busy' : 'refused'), ['name' => $host, 'status' => $answer->status(), 'wait' => min(600, max(1, (int) $answer->header('Retry-After') ?: (int) $answer->header('X-Ratelimit-Reset')))]);
                }

                return $answer;
            }
            if ($method === 'POST') {
                break;
            }
            $url = (string) UriResolver::resolve(new Uri($url), new Uri($answer->header('Location')));
            $headers = array_diff_key($headers, ['x-api-key' => 1]);
            $sink->restart();
        }

        throw new Trouble('refused', ['name' => (string) parse_url($url, PHP_URL_HOST), 'status' => 310]);
    }

    /** What the sources ask for: a name of its own, and how to reach the owner when the owner wants to be reached. */
    private static function agent(): string
    {
        $contact = (string) preg_replace('/[^\x21-\x7e]/', '', (string) Extensions::settings('market')->get('contact', ''));

        return 'pterodactyl-market-extension/1.0.0'.($contact === '' ? '' : " ($contact)");
    }

    /** @param string|null $known the address of this host, when it was looked up a moment ago @return array{string, int, string} */
    private static function check(string $url, ?string $known = null): array
    {
        $parts = parse_url($url) ?: [];
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        $port = $parts['port'] ?? 443;
        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || $port !== 443 || isset($parts['user']) || isset($parts['pass'])) {
            throw new Trouble('address');
        }
        // Only a plain name or an address: curl and the look-up read signs from other alphabets in different ways.
        if (! filter_var($host, FILTER_VALIDATE_IP) && ! preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $host)) {
            throw new Trouble('address');
        }

        return [$host, $port, $known ?? self::address($host)];
    }

    private static function address(string $host): string
    {
        $all = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
            array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        foreach ($all as $address) {
            if (! self::isPublic($address)) {
                throw new Trouble('address');
            }
        }

        return $all[0] ?? throw new Trouble('silent', ['name' => $host]);
    }

    public static function isPublic(string $address): bool
    {
        $raw = @inet_pton($address);
        // An IPv4 address in an IPv6 coat: ::ffff:a.b.c.d, 64:ff9b::a.b.c.d and 2002:abcd::.
        if ($raw !== false && strlen($raw) === 16) {
            $inner = match (true) {
                str_starts_with($raw, str_repeat("\0", 10)."\xff\xff"), str_starts_with($raw, "\x00\x64\xff\x9b".str_repeat("\0", 8)) => substr($raw, 12),
                str_starts_with($raw, "\x20\x02") => substr($raw, 2, 4),
                default => null,
            };
            if ($inner !== null) {
                return self::isPublic((string) inet_ntop($inner));
            }
        }
        // 100.64.0.0/10 belongs to providers and private meshes; PHP counts it as public.
        if (str_starts_with($address, '100.') && ($second = (int) explode('.', $address)[1]) >= 64 && $second < 128) {
            return false;
        }

        // 224.0.0.0/4 and ff00::/8 are for groups of machines.
        if ($raw === false || (strlen($raw) === 4 && (ord($raw[0]) & 0xF0) === 0xE0) || (strlen($raw) === 16 && $raw[0] === "\xff")) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
