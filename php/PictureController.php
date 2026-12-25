<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;

/** Pictures of projects, fetched by the panel and kept for a week. The visitor's browser never asks another site. */
final class PictureController
{
    private const array KINDS = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif', 'image/svg+xml'];

    /** One picture by itself: what cannot be made small, or the first time. */
    public function __invoke(Request $request): Response
    {
        $address = $request->query('of');
        abort_unless(self::signed($address, $request->query('by')), 404);

        try {
            $path = Originals::one($address);
        } catch (Trouble) {
            // The page shows its own drawing instead; asking again at once would only be rude.
            return new Response('', 404, ['Cache-Control' => 'private, max-age=600']);
        }
        $kind = self::kind($path);
        if ($kind === null) {
            File::put($path, '');
            abort(404);
        }

        return new Response((string) file_get_contents($path), 200, [
            'Content-Type' => $kind,
            'Cache-Control' => 'private, max-age=604800, immutable',
            'X-Content-Type-Options' => 'nosniff',
            // A drawing (SVG) opened by itself is a page. This one can do nothing.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    /** All pictures of a page in one question. {of, by, size} each; the answer says for each where it lies now, null to ask for it by itself, false for none. */
    public function many(Request $request): JsonResponse
    {
        $want = $request->validate(['pictures' => ['required', 'array', 'list', 'max:40'], 'pictures.*.of' => ['required', 'string', 'max:1500'], 'pictures.*.by' => ['required', 'string', 'size:32'], 'pictures.*.size' => ['required', 'string', Rule::in(array_keys(Thumbs::WIDTHS))]])['pictures'];
        $sizes = [];
        foreach ($want as $one) {
            abort_unless(self::signed($one['of'], $one['by']), 404);
            $sizes[$one['of']] = $one['size'];
        }
        $made = Thumbs::make($sizes);

        return new JsonResponse(['pictures' => array_map(fn (array $one): string|false|null => array_key_exists($one['of'], $made) ? $made[$one['of']] : false, $want)]);
    }

    private static function signed(mixed $address, mixed $by): bool
    {
        return is_string($address) && is_string($by) && hash_equals(Page::sign($address), $by);
    }

    /** What a file is, from what is in it. Null for everything that is no picture. */
    public static function kind(string $path): ?string
    {
        $kind = (string) mime_content_type($path);
        if ($kind === 'text/plain' || $kind === 'text/html' || $kind === 'text/xml') {
            $kind = preg_match('/^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>]*>\s*)?<svg[\s>]/s', (string) file_get_contents($path, length: 4096)) ? 'image/svg+xml' : $kind;
        }

        return in_array($kind, self::KINDS, true) ? $kind : null;
    }
}
