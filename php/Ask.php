<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/** Asks a source, remembers the answer, and keeps below what the source allows, for the whole panel together. */
final class Ask
{
    /** Questions a minute. Modrinth allows 300 for one address; the others name no number, so we stay small. */
    private const array PACE = ['modrinth' => 200, 'hangar' => 60, 'spiget' => 60, 'curseforge' => 60, 'umod' => 20, 'thunderstore' => 60];

    /**
     * @param  array<string, scalar|null>  $query
     * @param  array<string, string>  $headers
     * @return array{data: array<mixed>, headers: array<string, string>}
     */
    public static function full(string $source, string $url, array $query = [], int $minutes = 10, array $headers = [], ?array $post = null, bool $plain = false): array
    {
        $query = array_filter($query, fn (mixed $value): bool => $value !== null && $value !== '');
        $address = $query === [] ? $url : $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $key = 'market:ask:'.hash('sha256', $address.json_encode($post).implode('', $headers));
        $kept = Cache::get($key);
        if (is_array($kept) && $kept['at'] > time() - $minutes * 60) {
            return $kept['answer'];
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
        Cache::put($key, ['at' => time(), 'answer' => $answer], max(3600, $minutes * 120));

        return $answer;
    }

    /** @return array<mixed> */
    public static function json(string $source, string $url, array $query = [], int $minutes = 10, array $headers = [], ?array $post = null): array
    {
        return self::full($source, $url, $query, $minutes, $headers, $post)['data'];
    }

    /** An answer that is only words. */
    public static function text(string $source, string $url, int $minutes = 10): string
    {
        return self::full($source, $url, minutes: $minutes, plain: true)['data']['text'];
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
