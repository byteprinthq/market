<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/** Asks a source, remembers the answer, and keeps below what the source allows, for the whole panel together. */
final class Ask
{
    /** How a kept answer that is too old is taken: '' not at all, 'gentle' at once and renewed after ours is out, 'kept' the same, and nothing outside is asked now. */
    private static string $way = '';

    /** @var array<string, true> what is renewed after our answer is out */
    private static array $renewed = [];

    /** Questions a minute. Modrinth allows 300 for one address; the others name no number, so we stay small. */
    private const array PACE = ['modrinth' => 200, 'hangar' => 60, 'spiget' => 60, 'curseforge' => 60, 'umod' => 20, 'thunderstore' => 60, 'geysermc' => 30, 'pyrohost' => 10];

    /**
     * For lists to look at: what we were told before is shown at once, and asked again when our answer is out. Never for what gets installed.
     *
     * @template T
     *
     * @param  callable(): T  $ask
     * @param  bool  $now  only what is here already: a source that was never asked this ends in Trouble('later')
     * @return T
     */
    public static function gently(callable $ask, bool $now = false): mixed
    {
        [$before, self::$way] = [self::$way, $now ? 'kept' : 'gentle'];
        try {
            return $ask();
        } finally {
            self::$way = $before;
        }
    }

    /**
     * @param  array<string, scalar|null>  $query
     * @param  array<string, string>  $headers
     * @param  int  $keep  how many minutes an old answer may still be shown for
     * @return array{data: array<mixed>, headers: array<string, string>}
     */
    public static function full(string $source, string $url, array $query = [], int $minutes = 10, array $headers = [], ?array $post = null, bool $plain = false, int $keep = 60): array
    {
        $query = array_filter($query, fn (mixed $value): bool => $value !== null && $value !== '');
        $address = $query === [] ? $url : $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $key = 'market:ask:'.hash('sha256', $address.json_encode($post).implode('', $headers));
        $kept = Cache::get($key);
        if (is_array($kept) && $kept['at'] > time() - $minutes * 60) {
            return $kept['answer'];
        }
        if (self::$way !== '' && is_array($kept)) {
            self::renew($key, fn (): array => self::full($source, $url, $query, $minutes, $headers, $post, $plain, $keep));

            return $kept['answer'];
        }
        if (self::$way === 'kept') {
            throw new Trouble('later');
        }
        try {
            self::pace($source);
            $said = $post === null ? Outside::get($address, $headers) : Outside::post($address, $post, $headers);
            $data = $plain ? ['text' => mb_scrub($said->body())] : json_decode($said->body(), true);
            if (! is_array($data)) {
                throw new Trouble('refused', ['name' => $source, 'status' => $said->status()]);
            }
        } catch (Trouble $trouble) {
            if ($trouble->why === 'busy') {
                Cache::put("market:wait:$source", time() + (int) ($trouble->values['wait'] ?? 60), 600);
            }
            // An answer from a while ago is better than none; "it does not exist" is an answer.
            if (is_array($kept) && $trouble->passes()) {
                return $kept['answer'];
            }
            throw $trouble;
        }
        $answer = ['data' => $data, 'headers' => ['total' => $said->header('X-Total'), 'pages' => $said->header('X-Page-Count')]];
        Cache::put($key, ['at' => time(), 'answer' => $answer], max($keep * 60, $minutes * 120));

        return $answer;
    }

    /** @return array<mixed> */
    public static function json(string $source, string $url, array $query = [], int $minutes = 10, array $headers = [], ?array $post = null, int $keep = 60): array
    {
        return self::full($source, $url, $query, $minutes, $headers, $post, keep: $keep)['data'];
    }

    /** An answer that is only words. */
    public static function text(string $source, string $url, int $minutes = 10): string
    {
        return self::full($source, $url, minutes: $minutes, plain: true)['data']['text'];
    }

    /** Asks again once the browser has its answer. Many people with the same page ask only once. */
    private static function renew(string $key, callable $ask): void
    {
        if (isset(self::$renewed[$key]) || ! Cache::add("$key:renewed", true, 60)) {
            return;
        }
        self::$renewed[$key] = true;
        app()->terminating(function () use ($key, $ask): void {
            if (! isset(self::$renewed[$key])) {
                return; // a long-lived panel ends many answers
            }
            unset(self::$renewed[$key]);
            try {
                $ask();
            } catch (Trouble) {
                // The old answer stays until its time is over.
            }
        });
    }

    private static function pace(string $source): void
    {
        $wait = (int) Cache::get("market:wait:$source", 0) - time();
        if ($wait > 0) {
            throw new Trouble('busy', ['name' => $source, 'wait' => $wait]);
        }
        if (RateLimiter::tooManyAttempts("market:$source", self::PACE[$source])) {
            throw new Trouble('busy', ['name' => $source, 'wait' => max(1, RateLimiter::availableIn("market:$source"))]);
        }
        RateLimiter::hit("market:$source", 60);
    }
}
