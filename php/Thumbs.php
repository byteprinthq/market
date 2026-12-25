<?php

declare(strict_types=1);

namespace Market;

use GdImage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Pterodactyl\Services\Extensions\ExtensionAssetPublisher;

/**
 * Pictures of projects, made small once and then given out by the web server itself, without starting the panel for each of them.
 *
 * They lie beside the published files of Market, so they go with it when it is removed and stay when it is updated. Only pictures we drew anew are
 * there, never a file as it came. The name says nothing to anybody who does not know the key of the panel.
 */
final class Thumbs
{
    private const string FOLDER = 'pictures';

    /** Widths in pixels: a picture in a list, and one on the page of a project. */
    public const array WIDTHS = ['small' => 144, 'wide' => 1100];

    private const int MOST_FILES = 3000;

    private const int MOST_PIXELS = 6_000_000;

    /** A drawing this small goes along with the answer. */
    private const int MOST_DRAWING = 48 * 1024;

    /** The address of the finished picture, or null while there is none. */
    public static function ready(string $address, string $size): ?string
    {
        $name = self::name($address, $size);

        return is_file(self::folder().'/'.$name) ? '/assets/extensions/market/'.self::FOLDER.'/'.$name : null;
    }

    /**
     * Makes the ones that are missing, all in one go.
     *
     * @param  array<string, string>  $wanted  size by address; only addresses we signed
     * @return array<string, string|null> what to show by address: finished, a drawing within the answer, null for "ask for it by itself"; left out when it cannot be had
     */
    public static function make(array $wanted): array
    {
        $said = $missing = [];
        foreach ($wanted as $address => $size) {
            $ready = self::ready($address, $size);
            $ready === null ? $missing[] = $address : $said[$address] = $ready;
        }
        foreach (Originals::fetch($missing) as $address => $path) {
            if ($path === null) {
                $said[$address] = null;
            } elseif (($kind = PictureController::kind($path)) !== null) {
                $said[$address] = $kind === 'image/svg+xml' ? self::drawing($path) : self::draw($path, $address, $wanted[$address]);
            }
        }

        return $said;
    }

    private static function name(string $address, string $size): string
    {
        return substr(hash_hmac('sha256', "market-thumb:1:$size:$address", (string) config('app.key')), 0, 40).'.webp';
    }

    public static function folder(): string
    {
        return app(ExtensionAssetPublisher::class)->publishedPath('market').'/'.self::FOLDER;
    }

    /** SVG cannot be drawn here. As a part of the answer it is only ever a picture, never a page of its own. */
    private static function drawing(string $path): ?string
    {
        return filesize($path) <= self::MOST_DRAWING ? 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents($path)) : null;
    }

    private static function draw(string $path, string $address, string $size): ?string
    {
        // The size is read from the first bytes, before anything is unpacked.
        $about = @getimagesize($path);
        $read = match ($about[2] ?? null) {
            IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_GIF => 'imagecreatefromgif', IMAGETYPE_WEBP => 'imagecreatefromwebp', default => null
        };
        if ($read === null || ! function_exists($read) || ! function_exists('imagewebp') || $about[0] < 1 || $about[1] < 1 || $about[0] * $about[1] > self::MOST_PIXELS) {
            return null;
        }
        // One that moves stays as it is where it is large; in a list its first picture is enough.
        if ($size === 'wide' && self::moves($path, $about[2])) {
            return null;
        }
        $folder = self::folder();
        if (! is_dir(dirname($folder)) || (! is_dir($folder) && ! @mkdir($folder, 0755)) || ! is_writable($folder) || self::full($folder)) {
            return null;
        }
        $from = @$read($path);
        if (! $from instanceof GdImage) {
            return null;
        }
        $part = min(1, self::WIDTHS[$size] / ($size === 'wide' ? $about[0] : max($about[0], $about[1])));
        $to = imagecreatetruecolor($width = max(1, (int) round($about[0] * $part)), $height = max(1, (int) round($about[1] * $part)));
        imagealphablending($to, false);
        imagesavealpha($to, true);
        imagecopyresampled($to, $from, 0, 0, 0, 0, $width, $height, $about[0], $about[1]);
        $name = self::name($address, $size);
        // A name with a dot in front is never given out: nobody sees half a picture.
        $half = "$folder/.".Str::random(20);
        $done = @imagewebp($to, $half, 82) && filesize($half) > 0 && @rename($half, "$folder/$name");
        if (! $done) {
            @unlink($half);

            return null;
        }
        // The web server says nothing about how long a file may be kept, and browsers then take a tenth of its age. The name never means another picture.
        @touch("$folder/$name", time() - 300 * 86400);

        return self::ready($address, $size);
    }

    private static function moves(string $path, int $kind): bool
    {
        return match ($kind) {
            IMAGETYPE_GIF => substr_count((string) file_get_contents($path), "\x21\xF9\x04") > 1,
            IMAGETYPE_WEBP => str_contains((string) file_get_contents($path, length: 64), 'ANIM'),
            IMAGETYPE_PNG => str_contains((string) file_get_contents($path, length: 4096), 'acTL'),
            default => false,
        };
    }

    private static function full(string $folder): bool
    {
        static $count = null;
        $count ??= count(scandir($folder) ?: []);

        return $count++ >= self::MOST_FILES;
    }

    /** Pictures nobody made anew for a month go, and the oldest first when there are too many. The time a file was written is kept apart from the one it shows. */
    public static function tidy(bool $all): void
    {
        $folder = self::folder();
        $pictures = is_dir($folder) ? File::files($folder, true) : [];
        usort($pictures, fn ($a, $b): int => $b->getCTime() <=> $a->getCTime());
        foreach ($pictures as $at => $picture) {
            if ($all || $at >= self::MOST_FILES * 0.8 || $picture->getCTime() < time() - 30 * 86400) {
                @unlink($picture->getPathname());
            }
        }
    }
}
