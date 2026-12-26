<?php

declare(strict_types=1);

namespace Market;

use ZipArchive;

/**
 * An archive with packs for the Bedrock Edition: .mcpack, .mcaddon or .zip, also with .mcpack files inside of it.
 * Pages: learn.microsoft.com/minecraft/creator, "Pack manifest" (packmanifest) and "Packaging and versioning add-ons".
 * It comes from a stranger, so everything is counted before it is used, and only plain files below a manifest are let through.
 */
final class AddonPack
{
    public const string ENDING = '/\.(mcpack|mcaddon|zip)$/iD';

    private const int PACKS = 40;

    private const int FILES = 30000;

    /** So much may come out of an archive that was allowed in: more than that is no pack but a trap. */
    private const int BYTES = 2 * 1024 * 1024 * 1024;

    private const int MANIFEST = 262144;

    /** What has no place in a pack: programs, also behind another ending first. */
    private const string BARRED = '/\.(exe|dll|so|dylib|bat|cmd|ps1|sh|bash|jar|com|scr|msi|vbs|php|phar|py|elf|apk|deb|rpm)$/i';

    /** @var list<array{key: string, file: string, below: string, about: array<string, mixed>, files: int, bytes: int}> */
    private array $found = [];

    /** @var list<string> archives taken out of the archive, for as long as this object lives */
    private array $temp = [];

    private int $files = 0;

    private int $bytes = 0;

    private function __construct(private readonly string $name) {}

    public function __destruct()
    {
        array_map(fn (string $path): bool => @unlink($path), $this->temp);
    }

    public static function open(string $file, string $name): self
    {
        $pack = new self($name);
        $pack->scan($file, '', 0);
        if ($pack->found === []) {
            throw new Trouble('addon_none', ['name' => $name]);
        }

        return $pack;
    }

    /** @return list<array<string, mixed>> what is in it: key, files, bytes and what the manifest says */
    public function packs(): array
    {
        return array_map(fn (array $one): array => ['key' => $one['key'], 'files' => $one['files'], 'bytes' => $one['bytes']] + $one['about'], $this->found);
    }

    private function scan(string $file, string $inside, int $depth): void
    {
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new Trouble('addon_odd', ['name' => $inside ?: $this->name]);
        }
        try {
            if ($zip->numFiles > self::FILES) {
                throw new Trouble('addon_large', ['name' => $this->name]);
            }
            $manifests = $archives = [];
            for ($at = 0; $at < $zip->numFiles; $at++) {
                $about = $zip->statIndex($at, ZipArchive::FL_ENC_RAW);
                $name = self::clean((string) $about['name']);
                if (str_ends_with($name, '/')) {
                    continue;
                }
                $this->files++;
                $this->bytes += (int) $about['size'];
                if ($this->files > self::FILES || $this->bytes > self::BYTES) {
                    throw new Trouble('addon_large', ['name' => $this->name]);
                }
                if (! Names::isPath($name)) {
                    throw new Trouble('pack_path', ['name' => mb_substr((string) preg_replace('/\p{C}/u', '?', mb_scrub($name)), 0, 100)]);
                }
                if (preg_match('#(^|/)__MACOSX/#', $name)) {
                    continue;
                }
                if (strtolower(basename($name)) === 'manifest.json') {
                    $manifests[$name === basename($name) ? '' : dirname($name)] = ['at' => $at, 'size' => (int) $about['size']];
                } elseif (preg_match(self::ENDING, $name)) {
                    $archives[] = ['at' => $at, 'size' => (int) $about['size'], 'name' => $name];
                }
            }
            // The outermost manifest is the pack. One below another belongs to it (subpacks), not beside it.
            uksort($manifests, fn (string $a, string $b): int => strlen($a) <=> strlen($b));
            $tops = [];
            foreach ($manifests as $below => $one) {
                if (array_any($tops, fn (string $top): bool => $top === '' || str_starts_with("$below/", "$top/"))) {
                    continue;
                }
                $tops[] = $below;
                $this->add($zip, $file, $inside, (string) $below, $one);
            }
            foreach ($archives as $one) {
                if (array_any($tops, fn (string $top): bool => $top === '' || str_starts_with($one['name'], "$top/"))) {
                    continue; // something a pack carries along, no pack of its own
                }
                if ($depth >= 2) {
                    throw new Trouble('addon_deep', ['name' => $this->name]);
                }
                $path = $this->temp[] = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
                Pack::copy($file, $one['at'], $one['size'], $path);
                $this->scan($path, trim("$inside/{$one['name']}", '/'), $depth + 1);
            }
        } finally {
            $zip->close();
        }
    }

    /** Windows tools write zips with their own slash, and some begin with "./". */
    private static function clean(string $name): string
    {
        return (string) preg_replace('#^(\./)+#', '', str_replace('\\', '/', $name));
    }

    /** @param array{at: int, size: int} $manifest */
    private function add(ZipArchive $zip, string $file, string $inside, string $below, array $manifest): void
    {
        if (count($this->found) >= self::PACKS) {
            throw new Trouble('addon_many', ['name' => $this->name, 'most' => self::PACKS]);
        }
        $label = basename($below ?: ($inside ?: $this->name));
        $about = $manifest['size'] > self::MANIFEST ? null : self::manifest((string) $zip->getFromIndex($manifest['at'], self::MANIFEST));
        if ($about === null) {
            throw new Trouble('addon_manifest', ['name' => $label]);
        }
        $prefix = $below === '' ? '' : "$below/";
        $files = $bytes = 0;
        $names = [];
        for ($at = 0; $at < $zip->numFiles; $at++) {
            $one = $zip->statIndex($at, ZipArchive::FL_ENC_RAW);
            $name = self::clean((string) $one['name']);
            if (! str_starts_with($name, $prefix) || str_ends_with($name, '/') || preg_match('#(^|/)__MACOSX/#', $name)) {
                continue;
            }
            // "A.json" and "a.json" would be one file on some machines and two on others.
            if (isset($names[$low = mb_strtolower($name)])) {
                throw new Trouble('twice', ['name' => basename($name)]);
            }
            $names[$low] = true;
            if (preg_match(self::BARRED, $name)) {
                throw new Trouble('addon_program', ['name' => basename($name)]);
            }
            $files++;
            $bytes += (int) $one['size'];
            // The name people see may be a key of the pack's own words.
            if (str_contains($about['name'], 'pack.name') && $name === "{$prefix}texts/en_US.lang" && $one['size'] < 2 * 1024 * 1024) {
                $text = (string) $zip->getFromIndex($at);
                foreach (['name', 'text'] as $part) {
                    $about[$part] = ($word = self::said($text, $about[$part])) === null ? $about[$part] : self::word($word);
                }
            }
        }
        $about['name'] = in_array($about['name'], ['', 'pack.name'], true) ? self::word((string) preg_replace(self::ENDING, '', $label)) : $about['name'];
        $about['text'] = $about['text'] === 'pack.description' ? '' : $about['text'];
        $this->found[] = ['key' => substr(sha1("$inside|$below"), 0, 12), 'file' => $file, 'below' => $prefix, 'about' => $about, 'files' => $files, 'bytes' => $bytes];
    }

    /**
     * What a manifest says. Null: it is none.
     *
     * @return array{type: string, id: string, version: string, name: string, text: string, min: string, script: bool, beta: bool, needs: list<array{id: string, version: string}>}|null
     */
    public static function manifest(string $text): ?array
    {
        $said = json_decode(self::plain($text), true, 32);
        $head = is_array($said) ? ($said['header'] ?? null) : null;
        if (! is_array($head) || ($id = self::id($head['uuid'] ?? null)) === null || ! is_array($said['modules'] ?? null)) {
            return null;
        }
        $kinds = array_map(fn (mixed $one): string => is_array($one) && is_string($one['type'] ?? null) ? $one['type'] : '', array_slice($said['modules'], 0, 50));
        $type = match (true) {
            in_array('world_template', $kinds, true) => 'template',
            array_intersect($kinds, ['data', 'script', 'javascript', 'client_data']) !== [] => 'behavior',
            in_array('resources', $kinds, true) => 'resource',
            in_array('skin_pack', $kinds, true) => 'skin',
            default => 'other',
        };
        $needs = [];
        $beta = false;
        foreach (array_slice(is_array($said['dependencies'] ?? null) ? $said['dependencies'] : [], 0, 50) as $need) {
            if (! is_array($need)) {
                continue;
            }
            if (($other = self::id($need['uuid'] ?? null)) !== null) {
                $needs[] = ['id' => $other, 'version' => self::version($need['version'] ?? null)];
            } elseif (is_string($need['module_name'] ?? null) && is_string($need['version'] ?? null)) {
                // "2.4.0-beta", or "beta" alone: these need the experiment Beta APIs.
                $beta = $beta || str_contains($need['version'], 'beta');
            }
        }

        return [
            'type' => $type, 'id' => $id, 'version' => self::version($head['version'] ?? null), 'name' => self::word($head['name'] ?? ''), 'text' => self::word($head['description'] ?? ''),
            'min' => self::version($head['min_engine_version'] ?? null), 'script' => array_intersect($kinds, ['script', 'javascript']) !== [], 'beta' => $beta, 'needs' => $needs,
        ];
    }

    /** What a .lang file says for a key, without the note behind it. The file is a stranger's: nothing here goes through a line twice. */
    public static function said(string $text, string $key): ?string
    {
        return preg_match('/^'.preg_quote($key, '/').'=([^\r\n]*+)/m', $text, $line) === 1 ? rtrim(explode('#', $line[1], 2)[0], "\t") : null;
    }

    /** Notes and a comma too many are common in these files, and the game takes them. What never ends goes to the end, so that it is not looked for again from every sign in it. */
    public static function plain(string $text): string
    {
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $text = (string) preg_replace_callback('~"(?:[^"\\\\]|\\\\.?)*+(?:"|\z)|//[^\r\n]*+|/\*(?:[^*]|\*(?!/))*+(?:\*/|\z)~s', fn (array $part): string => $part[0][0] === '"' ? $part[0] : ' ', $text);

        return (string) preg_replace_callback('~"(?:[^"\\\\]|\\\\.?)*+(?:"|\z)|,(?=\s*[\]}])~s', fn (array $part): string => $part[0][0] === '"' ? $part[0] : '', $text);
    }

    private static function id(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $value) ? strtolower($value) : null;
    }

    /** [1, 2, 3] or "1.2.3-beta" */
    public static function version(mixed $value): string
    {
        if (is_array($value) && array_is_list($value) && count($value) <= 4 && array_all($value, fn (mixed $one): bool => is_int($one))) {
            return implode('.', $value);
        }

        return is_string($value) && preg_match('/^\d+\.\d+\.\d+([.+-][\w.+-]{1,40})?$/D', $value) ? $value : '';
    }

    private static function word(mixed $value): string
    {
        $value = is_string($value) ? mb_scrub($value) : '';

        // The game writes colours with a paragraph sign and a letter.
        return mb_substr(trim((string) preg_replace(['/\x{00A7}./u', '/[\p{C}\x{2028}\x{2029}]+/u'], ['', ' '], $value)), 0, 200);
    }

    /** Copies the files of one pack into a new zip, file by file, and stops where one is larger than it said. */
    public function gather(string $key, string $folder, string $to): void
    {
        $one = array_find($this->found, fn (array $one): bool => $one['key'] === $key) ?? throw new Trouble('missing', ['name' => $this->name]);
        $zip = new ZipArchive;
        $new = new ZipArchive;
        if ($zip->open($one['file'], ZipArchive::RDONLY) !== true || $new->open($to, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new Trouble('addon_odd', ['name' => $this->name]);
        }
        $parts = [];
        $held = 0;
        try {
            for ($at = 0; $at < $zip->numFiles; $at++) {
                $about = $zip->statIndex($at, ZipArchive::FL_ENC_RAW);
                $name = self::clean((string) $about['name']);
                if (! str_starts_with($name, $one['below']) || str_ends_with($name, '/') || preg_match('#(^|/)__MACOSX/#', $name)) {
                    continue;
                }
                $path = "$folder/".(strtolower(substr($name, strlen($one['below']))) === 'manifest.json' ? 'manifest.json' : substr($name, strlen($one['below'])));
                $size = (int) $about['size'];
                if ($size > 1024 * 1024) {
                    $part = $parts[] = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
                    Pack::copy($one['file'], $at, $size, $part);
                    $fine = $new->addFile($part, $path, flags: ZipArchive::FL_ENC_UTF_8);
                } else {
                    $in = $zip->getStreamIndex($at);
                    $text = $in === false ? false : stream_get_contents($in, $size + 1);
                    $in === false || fclose($in);
                    $fine = is_string($text) && strlen($text) === $size && $new->addFromString($path, $text, ZipArchive::FL_ENC_UTF_8);
                    $held += $size;
                }
                if (! $fine) {
                    throw new Trouble('addon_odd', ['name' => $this->name]);
                }
                $new->setCompressionName($path, ZipArchive::CM_DEFLATE, 1);
                $new->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, 0100644 << 16);
                // What is added stays in memory until the zip is written.
                if ($held > 8 * 1024 * 1024) {
                    if (! $new->close() || $new->open($to) !== true) {
                        throw new Trouble('addon_odd', ['name' => $this->name]);
                    }
                    $held = 0;
                }
            }
            if (! $new->close()) {
                throw new Trouble('addon_odd', ['name' => $this->name]);
            }
        } finally {
            $zip->close();
            array_map(fn (string $path): bool => @unlink($path), $parts);
        }
    }
}
