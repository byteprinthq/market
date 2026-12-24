<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

/** Pictures of projects, fetched by the panel and kept for a week. The visitor's browser never asks another site. */
final class PictureController
{
    private const array KINDS = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif', 'image/svg+xml'];

    public function __invoke(Request $request): Response
    {
        $address = $request->query('of');
        $by = $request->query('by');
        abort_unless(is_string($address) && is_string($by) && hash_equals(Page::sign($address), $by), 404);

        $path = self::folder().'/'.hash('sha256', $address);
        if (! is_file($path)) {
            try {
                $answer = Outside::get($address, ['Accept' => 'image/*'], 10, 6 * 1024 * 1024);
            } catch (Trouble) {
                // The page shows its own drawing instead; asking again at once would only be rude.
                return new Response('', 404, ['Cache-Control' => 'private, max-age=600']);
            }
            File::put($path, $answer->body(), true);
        }
        $kind = (string) mime_content_type($path);
        if ($kind === 'text/plain' || $kind === 'text/html' || $kind === 'text/xml') {
            $kind = preg_match('/^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>]*>\s*)?<svg[\s>]/s', (string) file_get_contents($path, length: 4096)) ? 'image/svg+xml' : $kind;
        }
        if (! in_array($kind, self::KINDS, true)) {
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

    public static function folder(): string
    {
        File::ensureDirectoryExists($folder = storage_path('app/private/market/pictures'), 0770);

        return $folder;
    }
}
