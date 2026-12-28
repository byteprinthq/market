<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\File;
use Throwable;
use ZipArchive;

/**
 * Several resource packs become one, because a server can only name one. What lies higher in the list wins, as in the game's own list.
 * Files that are lists by nature (words, sounds, fonts, atlases, older item models) are joined instead of replaced.
 */
final class Merger
{
    private const int FILES = 60000;

    private const int JSON = 4 * 1024 * 1024;

    /** All files unpacked. */
    private const int BYTES = 1536 * 1024 * 1024;

    /** @var array<string, string> path in the pack => file on the disk */
    private array $files = [];

    /** @var array<string, list<array<mixed>>> path => what each pack says, highest first */
    private array $lists = [];

    /** @var list<array<mixed>> the descriptions, highest first */
    private array $metas = [];

    private int $bytes = 0;

    private int $number = 0;

    private function __construct(private readonly string $folder) {}

    /** @param non-empty-list<string> $packs highest first @return array{sha1: string, size: int} */
    public static function make(array $packs, string $to, string $title): array
    {
        $folder = "$to.parts";
        File::deleteDirectory($folder);
        mkdir($folder, 0770, true);
        try {
            $one = new self($folder);
            foreach ($packs as $pack) {
                $one->add($pack);
            }
            $one->write("$to.part", $title);
            rename("$to.part", $to);

            return ['sha1' => (string) sha1_file($to), 'size' => (int) filesize($to)];
        } finally {
            File::deleteDirectory($folder);
            @unlink("$to.part");
        }
    }

    private function add(string $pack): void
    {
        $zip = new ZipArchive;
        if ($zip->open($pack, ZipArchive::RDONLY) !== true) {
            throw new Trouble('merge_pack', ['name' => 'zip']);
        }
        try {
            $root = $zip->getFromName('pack.mcmeta', self::JSON);
            $meta = is_string($root) ? self::json($root) : null;
            if ($meta === null) {
                throw new Trouble('merge_pack', ['name' => 'pack.mcmeta']);
            }
            $this->metas[] = $meta;
            $overlays = array_filter(array_column(self::entries($meta), 'directory'), is_string(...));
            for ($at = 0; $at < $zip->numFiles; $at++) {
                $about = $zip->statIndex($at);
                $path = is_array($about) ? (string) $about['name'] : '';
                if ($path === '' || str_ends_with($path, '/') || ! Names::isPath($path)) {
                    continue;
                }
                $first = explode('/', $path)[0];
                if ($path !== 'pack.png' && $first !== 'assets' && ! in_array($first, $overlays, true)) {
                    continue;
                }
                $list = self::isList($path);
                if (! $list && isset($this->files[$path])) {
                    continue;
                }
                if (++$this->number > self::FILES || $about['size'] > ($list ? self::JSON : self::BYTES)) {
                    throw new Trouble('merge_large');
                }
                $file = "$this->folder/$this->number";
                $this->copy($zip, $at, $file);
                $said = $list ? self::json((string) file_get_contents($file)) : null;
                if ($said !== null) {
                    $this->lists[$path][] = $said;
                } elseif (! isset($this->files[$path])) {
                    $this->files[$path] = $file;
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** What the archive says about its sizes is not believed: the bytes are counted while they come. */
    private function copy(ZipArchive $zip, int $at, string $file): void
    {
        $in = $zip->getStreamIndex($at);
        $out = fopen($file, 'wb');
        if ($in === false || $out === false) {
            throw new Trouble('merge_pack', ['name' => 'zip']);
        }
        $this->bytes += (int) stream_copy_to_stream($in, $out, self::BYTES - $this->bytes + 1);
        fclose($in);
        fclose($out);
        if ($this->bytes > self::BYTES) {
            throw new Trouble('merge_large');
        }
    }

    private function write(string $to, string $title): void
    {
        $zip = new ZipArchive;
        $zip->open($to, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $text = ['pack.mcmeta' => self::meta($this->metas, $title)];
        foreach ($this->lists as $path => $all) {
            $text[$path] = count($all) === 1 ? $all[0] : self::join((string) $path, $all);
            unset($this->files[$path]);
        }
        ksort($text);
        ksort($this->files);
        // The same packs in the same order make the same file: nobody has to fetch it again.
        foreach ($text as $path => $said) {
            $zip->addFromString((string) $path, (string) json_encode($said, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $zip->setMtimeName((string) $path, 315532800 + 86400);
        }
        foreach ($this->files as $path => $file) {
            $path = (string) $path;
            $zip->addFile($file, $path);
            $zip->setMtimeName($path, 315532800 + 86400);
            // Pictures and sounds are small already.
            $zip->setCompressionName($path, preg_match('/\.(png|ogg)$/i', $path) ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE);
        }
        if (! $zip->close()) {
            throw new Trouble('unknown');
        }
    }

    private static function isList(string $path): bool
    {
        return preg_match('~(^|/)assets/[^/]+/(lang/[^/]+\.json|sounds\.json|atlases/.+\.json|font/.+\.json|models/item/.+\.json)$~D', $path) === 1;
    }

    /** @return array<mixed>|null */
    private static function json(string $text): ?array
    {
        try {
            $said = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $text), true, 64, JSON_THROW_ON_ERROR);

            return is_array($said) ? $said : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param non-empty-list<array<mixed>> $all highest first @return array<mixed> */
    public static function join(string $path, array $all): array
    {
        $key = match (true) {
            str_contains($path, '/atlases/') => 'sources', str_contains($path, '/font/') => 'providers', str_contains($path, '/models/item/') => 'overrides', default => null,
        };
        if ($key === null) {
            return array_replace(...array_reverse($all));
        }
        $lists = array_map(fn (array $one): array => is_array($one[$key] ?? null) ? array_values($one[$key]) : [], $all);
        // Of the changed looks of an item the last one that fits counts; of letters the first one that has them.
        $list = array_merge(...($key === 'overrides' ? array_reverse($lists) : $lists));
        if ($list === []) {
            return $all[0];
        }

        return [$key => array_values(array_intersect_key($list, array_unique(array_map(json_encode(...), $list))))] + $all[0];
    }

    /** @param array<mixed> $meta @return list<array<mixed>> */
    private static function entries(array $meta): array
    {
        $said = $meta['overlays']['entries'] ?? null;

        return is_array($said) ? array_values(array_filter($said, is_array(...))) : [];
    }

    /** One description for all: made for every version that one of them is made for. @param non-empty-list<array<mixed>> $metas @return array<string, mixed> */
    public static function meta(array $metas, string $title): array
    {
        [$from, $to, $new] = [[], [], false];
        foreach ($metas as $meta) {
            $pack = is_array($meta['pack'] ?? null) ? $meta['pack'] : [];
            $said = $pack['supported_formats'] ?? null;
            $first = fn (mixed $one): ?int => is_int($one) ? $one : (is_array($one) && is_int($one[0] ?? null) ? $one[0] : null);
            $range = [$pack['pack_format'] ?? null, $first($pack['min_format'] ?? null), $first($pack['max_format'] ?? null), ...(is_int($said) ? [$said] : (is_array($said) ? array_values($said) : []))];
            $range = array_filter($range, is_int(...));
            if ($range !== []) {
                $from[] = min($range);
                $to[] = max($range);
            }
            $new = $new || isset($pack['min_format']);
        }
        $from = $from === [] ? 1 : min($from);
        $to = $to === [] ? $from : max($to);
        $format = $metas[0]['pack']['pack_format'] ?? null;
        $entries = array_merge(...array_map(self::entries(...), array_reverse($metas)));
        $words = array_replace(...array_map(fn (array $meta): array => is_array($meta['language'] ?? null) ? $meta['language'] : [], array_reverse($metas)));

        return ['pack' => ['pack_format' => is_int($format) ? $format : $to, 'supported_formats' => ['min_inclusive' => $from, 'max_inclusive' => $to], 'description' => mb_substr($title, 0, 120)] + ($new || $to > 64 ? ['min_format' => $from, 'max_format' => $to] : [])]
            + ($entries === [] ? [] : ['overlays' => ['entries' => $entries]]) + ($words === [] ? [] : ['language' => $words]);
    }
}
