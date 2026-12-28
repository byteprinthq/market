<?php

declare(strict_types=1);

namespace Market;

use Pterodactyl\Contracts\Servers\SendsServerPower;
use GuzzleHttp\Psr7\Utils;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Daemon\FilesClient;

/** The files of one server, through its node. Folders are remembered as long as this object lives and nothing here changes them. */
final class Node
{
    /** What Market puts aside and what is on its way in: hidden, below the server's own folder, so the owner of the server can always get at it. */
    public const string HOME = '.market';

    private readonly FilesClient $files;

    private readonly DaemonConnection $line;

    /** @var array<string, array<string, array{name: string, size: int, folder: bool, modified: string}>> */
    private array $seen = [];

    public function __construct(private readonly Server $server)
    {
        $this->files = Daemon::server($server)->files();
        $this->line = DaemonConnection::forNode($server->node);
    }

    /** @return array<string, array{name: string, size: int, folder: bool, modified: string}> empty when there is no such folder */
    public function folder(string $path): array
    {
        $path = trim($path, '/');

        return $this->seen[$path] ??= $this->look($path);
    }

    /** @return array{name: string, size: int, folder: bool, modified: string}|null */
    public function stat(string $path): ?array
    {
        $path = trim($path, '/');

        return $this->folder(self::parent($path))[basename($path)] ?? null;
    }

    public function text(string $path, int $limit = 262144): ?string
    {
        $there = $this->stat($path);
        if ($there === null || $there['folder'] || $there['size'] > $limit) {
            return null;
        }

        return $this->ask(fn (): string => $this->files->getContent("/$path", $limit));
    }

    /** @return array{size: int, sha1: string, sha256: string, sha512: string} */
    public function fetch(string $path, string $to, int $limit, int $seconds = 40): array
    {
        $sink = new Capped(Utils::streamFor(Utils::tryFopen($to, 'w+b')), $limit);
        try {
            $this->ask(fn () => $this->line->request('GET', $this->address('contents'), ['query' => ['file' => "/$path"], 'sink' => $sink, 'timeout' => $seconds]));

            return $sink->sums();
        } finally {
            $sink->close();
        }
    }

    public function write(string $path, string $text): void
    {
        $this->ask(fn () => $this->files->putContent("/$path", $text));
        $this->forget($path);
    }

    public function send(string $from, string $path, int $seconds = 40): void
    {
        $file = Utils::streamFor(Utils::tryFopen($from, 'rb'));
        try {
            $this->ask(fn () => $this->line->request('POST', $this->address('write'), ['query' => ['file' => "/$path"], 'body' => $file, 'timeout' => $seconds]));
        } finally {
            $file->close();
        }
        $this->forget($path);
    }

    /** Wings says nothing when there was nothing to move and refuses to move onto something, so both ends are looked at. */
    public function move(string $from, string $to): void
    {
        if ($this->stat($to) !== null) {
            throw new Trouble('there', ['name' => $to]);
        }
        $this->ask(fn () => $this->files->renameFiles('/', [['from' => $from, 'to' => $to]]));
        $this->forget($from, $to);
        if ($this->stat($to) === null) {
            throw new Trouble('missing', ['name' => $from]);
        }
    }

    /** Many at once. What is not there is left out; nothing may be where they go. @param array<string, string> $names new by old */
    public function moveAll(array $names): void
    {
        $names = array_filter($names, fn (string $to, string|int $from): bool => $this->stat((string) $from) !== null, ARRAY_FILTER_USE_BOTH);
        if ($names === []) {
            return;
        }
        if (array_any($names, fn (string $to): bool => $this->stat($to) !== null)) {
            throw new Trouble('there', ['name' => 'files']);
        }
        $this->ask(fn () => $this->files->renameFiles('/', array_map(fn (string $to, string|int $from): array => ['from' => (string) $from, 'to' => $to], $names, array_keys($names))));
        $this->seen = [];
    }

    /** @param list<string> $paths */
    public function deleteAll(array $paths): void
    {
        $paths = array_values(array_filter($paths, fn (string $path): bool => $this->stat($path) !== null));
        if ($paths !== []) {
            $this->ask(fn () => $this->files->deleteFiles('/', $paths));
            $this->seen = [];
        }
    }

    public function make(string $folder): void
    {
        $this->ask(fn () => $this->files->createDirectory($folder, '/'));
        $this->forget($folder);
    }

    /** Unpacks a zip into the folder of the server. Files that are there are written over. */
    public function unpack(string $zip, int $seconds): void
    {
        try {
            $this->ask(fn () => $this->line->request('POST', $this->address('decompress'), ['json' => ['root' => '/', 'file' => $zip], 'timeout' => $seconds]));
        } finally {
            $this->seen = [];
        }
    }

    public function delete(string $path): void
    {
        if ($this->stat($path) === null) {
            return;
        }
        $this->ask(fn () => $this->files->deleteFiles('/', [$path]));
        $this->forget($path);
    }

    /** Takes away a folder of ours, and the one around it when it was the last. */
    public function tidy(string $home): void
    {
        $this->delete($home);
        if ($this->stat(self::HOME) !== null && $this->folder(self::HOME) === []) {
            $this->delete(self::HOME);
        }
    }

    /** The node fetches the file by itself. The answer is the number of the download, to ask for later. */
    public function pull(string $url, string $path): string
    {
        $answer = $this->ask(fn () => $this->files->pull($url, '/'.self::parent($path), ['filename' => basename($path), 'foreground' => false]));
        $this->forget($path);

        return (string) $answer->json('identifier');
    }

    public function pulling(string $number): bool
    {
        $answer = $this->ask(fn () => $this->line->request('GET', $this->address('pull')));

        return in_array($number, array_column($answer->json('downloads') ?? [], 'Identifier'), true);
    }

    /** @return array{running: bool, uptime: int} */
    public function state(): array
    {
        $now = $this->status();

        return ['running' => $now['state'] !== 'offline', 'uptime' => $now['uptime']];
    }

    /** @return array{state: string, uptime: int, disk: int} seconds and bytes */
    public function status(): array
    {
        $details = $this->ask(fn (): array => json_decode((string) json_encode(Daemon::server($this->server)->details()), true));

        return ['state' => (string) ($details['state'] ?? 'offline'), 'uptime' => intdiv((int) ($details['utilization']['uptime'] ?? 0), 1000), 'disk' => (int) ($details['utilization']['disk_bytes'] ?? 0)];
    }

    public function power(string $signal): void
    {
        $this->ask(fn () => app(SendsServerPower::class)->send($this->server, $signal));
    }

    /** The last lines of the console. @return list<string> */
    public function logs(int $lines): array
    {
        return $this->ask(fn (): array => Daemon::server($this->server)->logs($lines));
    }

    public static function parent(string $path): string
    {
        $folder = dirname(trim($path, '/'));

        return $folder === '.' ? '' : trim($folder, '/');
    }

    private function look(string $path): array
    {
        // Asked for a folder that is not there, Wings answers with an error; its parent knows better.
        if ($path !== '' && ! ($this->stat($path)['folder'] ?? false)) {
            return [];
        }
        $found = [];
        $this->ask(function () use ($path, &$found): void {
            Listing::each($this->server, "/$path", function (array $one) use (&$found): void {
                $found[$one['name']] = ['name' => $one['name'], 'size' => (int) ($one['size'] ?? 0), 'folder' => ! ($one['file'] ?? true), 'modified' => (string) ($one['modified'] ?? '')];
            });
        });

        return $found;
    }

    /** A new file may have brought its folders along, a moved one may have taken a whole folder with it. */
    private function forget(string ...$paths): void
    {
        foreach ($paths as $path) {
            $path = trim($path, '/');
            foreach (array_keys($this->seen) as $known) {
                if ($known === '' || str_starts_with("$path/", "$known/") || str_starts_with("$known/", "$path/")) {
                    unset($this->seen[$known]);
                }
            }
        }
    }

    private function address(string $what): string
    {
        return "/api/servers/{$this->server->uuid}/files/$what";
    }

    private function ask(callable $question): mixed
    {
        try {
            return $question();
        } catch (DaemonConnectionException $exception) {
            // The node's own words hold paths of the machine; they go to the panel's log, not to the person.
            $said = $exception->getPrevious() instanceof \Illuminate\Http\Client\RequestException ? $exception->getPrevious()->response->body() : '';
            if (str_contains($said, 'disk space')) {
                throw new Trouble('space');
            }
            report($exception);
            throw new Trouble('node', status: 502);
        }
    }
}
