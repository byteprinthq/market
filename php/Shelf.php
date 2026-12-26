<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Market\Sources\Hangar;
use Market\Sources\Modrinth;
use Market\Sources\Sources;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/** What is on a server now: read from its folders, not from memory, so files somebody put there by hand are seen as well. */
final class Shelf
{
    private const array ENDINGS = ['plugin' => ['jar'], 'mod' => ['jar'], 'datapack' => ['zip']];

    public const string OFF = '.disabled';

    /** How the files are called that lie in the panel's temporary folder for a moment. */
    public const string TEMP = 'market-temp-';

    public function __construct(private readonly Server $server, private readonly Setup $setup, private readonly Node $node) {}

    public static function limit(): int
    {
        return max(1, (int) Extensions::settings('market')->get('max_mb', 256)) * 1024 * 1024;
    }

    /** @return array<string, string> folder by kind */
    public function folders(): array
    {
        $found = [];
        foreach (['plugin', 'mod', 'datapack'] as $type) {
            if ($this->setup->can($type) && ($folder = $this->setup->folderFor($type)) !== null) {
                $found[$type] = $folder;
            }
        }

        return $found;
    }

    /**
     * Every folder to look into: also the data packs somebody has put into another world with Market.
     *
     * @return array<string, string> kind by folder
     */
    public function places(): array
    {
        $places = array_flip($this->folders());
        if (isset($this->folders()['datapack'])) {
            foreach (Known::query()->where('server_id', $this->server->id)->where('path', 'like', '%/datapacks/%')->pluck('path') as $path) {
                $places[Node::parent($path)] ??= 'datapack';
            }
        }

        return $places;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $known = Known::query()->where('server_id', $this->server->id)->get()->keyBy('path');
        $found = [];
        foreach ($this->places() as $folder => $type) {
            $folder = (string) $folder;
            foreach ($this->node->folder($folder) as $name => $file) {
                $name = (string) $name;
                $path = "$folder/$name";
                if (! $this->belongs($type, $name, $file['folder'])) {
                    continue;
                }
                $row = $known->get($path);
                $same = $row !== null && ($file['folder'] || ($row->size === $file['size'] && $row->modified === $file['modified']));
                $found[] = [
                    'path' => $path, 'name' => $name, 'type' => $type, 'size' => $file['folder'] ? null : $file['size'], 'modified' => $file['modified'], 'folder' => $file['folder'],
                    'off' => str_ends_with($name, self::OFF), 'settings' => $same ? $this->settings($type, $folder, $row->about['name'] ?? '') : null,
                    'read' => $file['folder'] || ($same && $row->sha1 !== null && ($row->origin !== null || $row->asked_at !== null)) || $file['size'] > self::limit(),
                    'about' => $same ? $row->about : null, 'origin' => $same ? $row->origin : null, 'sha1' => $same ? $row->sha1 : null,
                ];
            }
        }

        return $found;
    }

    /**
     * Deleted by hand or by the server itself: what we knew about these has to go too. Folders this software does not use were not looked at, so
     * nothing is said about them: whoever chose the wrong software for a moment loses nothing.
     *
     * @param list<array<string, mixed>> $files
     * @return list<int>
     */
    public function gone(array $files): array
    {
        $there = array_fill_keys(array_column($files, 'path'), true);
        $places = $this->places();

        return Known::query()->where('server_id', $this->server->id)->get(['id', 'path'])->filter(fn (Known $row): bool => isset($places[Node::parent($row->path)]) && ! isset($there[$row->path]))->pluck('id')->all();
    }

    /** The folder a plugin keeps its settings and data in: beside it, with the name it gives itself. */
    private function settings(string $type, string $folder, string $name): ?string
    {
        return $type === 'plugin' && $name !== '' && Names::isPath($name) && ! str_contains($name, '/') && ($this->node->stat("$folder/$name")['folder'] ?? false) ? "$folder/$name" : null;
    }

    private function belongs(string $type, string $name, bool $folder): bool
    {
        if ($this->setup->about()['game'] === 'valheim') {
            return $folder || preg_match('/\.dll('.preg_quote(self::OFF, '/').')?$/i', $name) === 1;
        }
        if ($folder) {
            return $type === 'datapack';
        }
        $endings = $this->setup->software === 'rust' ? ['cs'] : self::ENDINGS[$type];

        return in_array(strtolower(pathinfo(str_ends_with($name, self::OFF) ? substr($name, 0, -strlen(self::OFF)) : $name, PATHINFO_EXTENSION)), $endings, true);
    }

    /** Reads files nobody has read yet, for a few seconds. @return int how many are left */
    public function identify(int $seconds = 8): int
    {
        $end = microtime(true) + $seconds;
        $all = $this->all();
        if (($gone = $this->gone($all)) !== []) {
            Known::query()->whereKey($gone)->delete();
        }
        $open = array_values(array_filter($all, fn (array $one): bool => ! $one['read'] && $one['sha1'] === null));
        $done = 0;
        foreach ($open as $one) {
            if ($done > 0 && microtime(true) > $end) {
                break;
            }
            $temp = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
            try {
                $sums = $this->node->fetch($one['path'], $temp, self::limit(), 12);
                $about = str_ends_with(strtolower($one['name']), '.cs') ? self::script((string) file_get_contents($temp, length: 20000)) : Jar::about($temp);
                Known::keep($this->server->id, $one['path'], ['size' => $one['size'], 'modified' => $one['modified'], 'sha1' => $sums['sha1'], 'about' => ($about ?? ['kind' => 'other', 'name' => '', 'version' => '', 'text' => '']) + ['sha256' => $sums['sha256']], 'origin' => null, 'change_id' => null, 'asked_at' => null]);
            } catch (Trouble $trouble) {
                if ($trouble->why === 'node') {
                    throw $trouble;
                }
                Known::keep($this->server->id, $one['path'], ['size' => $one['size'], 'modified' => $one['modified'], 'sha1' => str_repeat('0', 40), 'about' => null, 'origin' => null, 'asked_at' => now()]);
            } finally {
                @unlink($temp);
            }
            $done++;
        }
        $left = count($open) - $done;

        return $left > 0 ? $left : $this->recognise($end);
    }

    /** Asks where the files come from: Modrinth for all of them at once, Hangar one by one for the rest. Again only after a day. @return int how many are left */
    private function recognise(float $end): int
    {
        $rows = Known::query()->where('server_id', $this->server->id)->whereNotNull('sha1')->whereNull('origin')->where(fn ($query) => $query->whereNull('asked_at')->orWhere('asked_at', '<', now()->subDay()))->get();
        if ($rows->isEmpty()) {
            return 0;
        }
        $found = $projects = [];
        $asked = now();
        if (Sources::on('modrinth') && $this->setup->about()['game'] === 'minecraft') {
            try {
                $modrinth = new Modrinth;
                $found = $modrinth->known($rows->pluck('sha1')->unique()->values()->all());
                $projects = $found === [] ? [] : $modrinth->projects(array_column($found, 'project'));
            } catch (Trouble) {
                $asked = now()->subHours(23); // the names from the files are enough for an hour
            }
        }
        $left = $rows->count();
        $places = $this->places();
        foreach ($rows as $row) {
            $type = $places[Node::parent($row->path)] ?? 'mod';
            $version = $found[$row->sha1] ?? null;
            $hit = $version === null ? null : ($projects[$version['project']] ?? null);
            $sha256 = $row->about['sha256'] ?? null;
            if ($hit === null && $sha256 !== null && microtime(true) > $end) {
                continue;
            }
            $row->update(['asked_at' => $asked, 'origin' => $hit !== null ? self::origin($hit, $version, $type) : ($sha256 === null ? null : $this->hangar($sha256, $type)), 'about' => $row->about === null ? null : array_diff_key($row->about, ['sha256' => 1])]);
            $left--;
        }

        return $left;
    }

    private function hangar(string $sha256, string $type): ?array
    {
        if ($type !== 'plugin' || ! Sources::on('hangar') || ! isset($this->setup->about()['platform'])) {
            return null;
        }
        try {
            $found = (new Hangar)->known($sha256, $this->setup);
        } catch (Trouble) {
            return null;
        }

        return ($found['version'] ?? null) === null ? null : self::origin($found['hit'], $found['version'], $type);
    }

    /** What is remembered about where a file came from. */
    public static function origin(array $hit, array $version, string $type): array
    {
        return ['source' => $hit['source'], 'project' => $hit['id'], 'slug' => $hit['slug'], 'version' => $version['id'], 'number' => $version['number'], 'title' => $hit['title'], 'icon' => $hit['icon'], 'link' => $hit['link'], 'date' => $version['date'], 'type' => $type];
    }

    /** [Info("Give", "MrBlue", "3.4.1")] stands at the top of every plugin for Rust. */
    public static function script(string $text): array
    {
        $info = preg_match('/\[Info\(\s*"([^"]{1,100})"\s*,\s*"[^"]*"\s*,\s*"([^"]{1,40})"/', $text, $part) ? [$part[1], $part[2]] : ['', ''];
        $about = preg_match('/\[Description\(\s*"([^"]{1,200})"/', $text, $part) ? $part[1] : '';

        return ['kind' => 'plugin', 'name' => $info[0], 'version' => $info[1], 'text' => $about];
    }

    /** @return array<string, array{id: string, number: string}> the newer version by path */
    public function updates(bool $again = false): array
    {
        $key = $this->key();
        if ($again) {
            Cache::forget($key);
        }

        return Cache::remember($key, 1800, function (): array {
            $found = $this->newer();
            Look::found($this->server, count($found));

            return $found;
        });
    }

    /** The same without asking anybody: null when it is not known now. @return array<string, array{id: string, number: string}>|null */
    public function updatesKnown(): ?array
    {
        return Cache::get($this->key());
    }

    private function key(): string
    {
        return "market:updates:{$this->server->id}:".md5(json_encode([Limits::sources($this->server), Limits::kinds($this->server), $this->setup->toArray(), Known::query()->where('server_id', $this->server->id)->orderBy('id')->pluck('sha1', 'path')]) ?: '');
    }

    private function newer(): array
    {
        $found = [];
        $rows = array_filter($this->all(), fn (array $one): bool => $one['origin'] !== null && Sources::on($one['origin']['source'])
            && in_array($one['origin']['source'], Limits::sources($this->server), true) && in_array($one['type'], Limits::kinds($this->server), true));
        foreach ($this->folders() as $type => $_) {
            $here = array_filter($rows, fn (array $one): bool => $one['type'] === $type && $one['origin']['source'] === 'modrinth' && $one['sha1'] !== null);
            $new = $here === [] ? [] : (new Modrinth)->newer(array_values(array_unique(array_column($here, 'sha1'))), $this->setup, $type);
            foreach ($here as $one) {
                $version = $new[$one['sha1']] ?? null;
                if ($version !== null && $version['project'] === $one['origin']['project'] && self::isNewer($version, $one['origin'])) {
                    $found[$one['path']] = ['id' => $version['id'], 'number' => $version['number']];
                }
            }
        }
        foreach (array_slice(array_filter($rows, fn (array $one): bool => $one['origin']['source'] !== 'modrinth'), 0, 40) as $one) {
            try {
                $version = self::best(Sources::get($one['origin']['source'])->versions($one['origin']['project'], $this->setup, $one['type'], true));
            } catch (Trouble) {
                continue;
            }
            if ($version !== null && $version['away'] === null && self::isNewer($version, $one['origin'])) {
                $found[$one['path']] = ['id' => $version['id'], 'number' => $version['number']];
            }
        }

        return $found;
    }

    private static function isNewer(array $version, array $origin): bool
    {
        return $version['id'] !== $origin['version'] && strtotime($version['date']) > strtotime($origin['date'] ?: '1970-01-01');
    }

    /** The newest release; when there never was one, the newest of what there is. @param list<array<string, mixed>> $versions */
    public static function best(array $versions): ?array
    {
        return array_find($versions, fn (array $one): bool => $one['channel'] === 'release') ?? $versions[0] ?? null;
    }
}
