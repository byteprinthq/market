<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Backup;
use Throwable;

/**
 * Carries out the steps of a change. A new file is first brought into the change's own folder on the server and checked there;
 * only then the old one is put aside and the new one moved to its place. Stopped anywhere, the next run goes on from the same point.
 */
final class Worker
{
    /** Where the node may fetch by itself: well known places, and only files whose checksum is known. Everything else goes through the panel. */
    private const array DIRECT = ['cdn.modrinth.com', 'hangarcdn.papermc.io', ...Pack::HOSTS];

    /** Seconds after which no new step is begun. */
    private const int SPAN = 25;

    private const int TRIES = 4;

    /** Workers that may die in one step, one after the other. */
    private const int DEATHS = 20;

    private readonly Node $node;

    private readonly float $began;

    public function __construct(private readonly Change $change)
    {
        $this->node = new Node($change->server);
        $this->began = microtime(true);
    }

    public function run(): void
    {
        $lock = Cache::lock("market:work:{$this->change->id}", 75);
        if (! $lock->get()) {
            return;
        }
        $wait = null;
        try {
            $this->change->refresh();
            // A worker that dies runs no catch: the try is counted before the work, so that the change is not started again for ever.
            // Every finished step starts the count again: a panel that is restarted now and then costs nothing, only one step that kills every time.
            $tried = "market:tried:{$this->change->id}";
            Cache::add($tried, 0, 86400);
            if (Cache::increment($tried) > self::DEATHS) {
                Cache::forget($tried);
                $this->change->update(['status' => 'failed', 'trouble' => ['why' => 'unknown', 'values' => (object) []]]);

                return;
            }
            $wait = match ($this->change->status) {
                'reading' => $this->read(),
                'waiting', 'running' => $this->forward(),
                'undoing' => $this->back(),
                default => null,
            };
            Cache::forget($tried);
        } catch (Trouble $trouble) {
            $wait = $this->stumble($trouble);
        } catch (Throwable $throwable) {
            report($throwable);
            $wait = $this->stumble(new Trouble('unknown'));
        } finally {
            $lock->release();
        }
        if ($wait !== null) {
            ChangeJob::dispatch($this->change->id)->delay($wait > 0 ? now()->addSeconds($wait) : null);
        }
    }

    /** What goes away by itself is tried again a few times; everything else stops here and waits for a person. */
    private function stumble(Trouble $trouble): ?int
    {
        if ($trouble->passes() && $this->change->tries < self::TRIES) {
            $this->change->update(['tries' => $this->change->tries + 1, 'updated_at' => now()]);

            return min(60, max(5 * $this->change->tries, (int) ($trouble->values['wait'] ?? 0)));
        }
        $this->change->update(['status' => 'failed', 'trouble' => ['why' => $trouble->why, 'values' => (object) $trouble->values]]);
        $log = Activity::event('market:failed')->subject($this->change->server)->property(['name' => $this->change->about['title'] ?? '', 'reason' => $trouble->words()]);
        ($this->change->user === null ? $log : $log->actor($this->change->user))->log();

        return null;
    }

    private function late(): bool
    {
        return microtime(true) - $this->began > self::SPAN;
    }

    private function left(): int
    {
        return max(5, (int) (54 - (microtime(true) - $this->began)));
    }

    /** Seconds until the next run, 0 for at once, null when it is finished. */
    private function forward(): ?int
    {
        if ($this->change->kind === 'pack' && ! $this->change->steps()->exists()) {
            $agreed = $this->change->about['agreed'];
            $this->change->plan(Pack::open($this->fetchPack())->steps($this->change, Setup::of($this->change->server, $this->node), $this->node, $agreed['aside'], $agreed['backup']));
        }
        $this->change->update(['status' => 'running', 'trouble' => null, 'about' => ['steps' => $this->change->about['steps'] ?? $this->change->steps()->count()] + $this->change->about]);
        while (($some = $this->change->steps()->where('done', false)->limit(20)->get())->isNotEmpty()) {
            foreach ($some as $at => $step) {
                if ($this->late()) {
                    $this->change->touch();

                    return 0;
                }
                if ($step->act === 'put') {
                    $this->ahead($some->slice($at, 3)->all());
                }
                if (! $this->act($step)) {
                    $this->change->touch();

                    return 3;
                }
                $step->update(['done' => true]);
                Cache::forget("market:tried:{$this->change->id}");
                if ($this->change->tries > 0) {
                    $this->change->update(['tries' => 0]);
                }
            }
        }
        $this->finish('done');

        return null;
    }

    private function back(): ?int
    {
        $this->settleHalf();
        while (($some = $this->change->steps()->reorder('place', 'desc')->where('done', true)->limit(20)->get())->isNotEmpty()) {
            foreach ($some as $step) {
                if ($this->late()) {
                    $this->change->touch();

                    return 0;
                }
                $this->takeBack($step);
                $step->update(['done' => false]);
                Cache::forget("market:tried:{$this->change->id}");
            }
        }
        $this->finish('undone');

        return null;
    }

    private function finish(string $status): void
    {
        $this->node->delete($this->change->home('new'));
        $kept = $this->node->folder($this->change->home()) !== [];
        if (! $kept) {
            $this->node->tidy($this->change->home());
        }
        @unlink($this->change->pack());
        Setup::forget($this->change->server);
        $this->change->update(['status' => $status, 'trouble' => null, 'tries' => 0, 'kept' => $status === 'done' || $kept]);
    }

    private function act(Step $step): bool
    {
        return match ($step->act) {
            'backup' => $this->backup($step),
            'aside' => $this->aside($step),
            'put' => $this->put($step),
            'entry' => $this->entry($step),
            'unpack' => $this->unpack($step),
            'rename' => $this->rename($step),
            'lines' => $this->lines($step),
            default => throw new Trouble('unknown'),
        };
    }

    private function backup(Step $step): bool
    {
        $backup = Backup::query()->where('server_id', $this->change->server_id)->where('uuid', $step->data['backup'])->first();
        if ($backup === null || ($backup->completed_at !== null && ! $backup->is_successful)) {
            throw new Trouble('backup');
        }

        return $backup->completed_at !== null;
    }

    private function aside(Step $step): bool
    {
        $this->putAside($step, [$step->path]);

        return true;
    }

    /** @param list<string> $paths */
    private function putAside(Step $step, array $paths): void
    {
        foreach ($paths as $path) {
            $kept = $this->change->home("old/$path");
            if ($this->node->stat($kept) === null && $this->node->stat($path) !== null) {
                $step->note(['was' => ($step->data['was'] ?? []) + [$path => Known::at($this->change->server_id, $path)?->carry()]]);
                $this->node->move($path, $kept);
            }
            Known::drop($this->change->server_id, $path);
        }
    }

    /** The last part of everything that brings a file: the old one away, the new one to its place. */
    private function place(Step $step, string $from, ?string $sha1, ?array $about): bool
    {
        if ($this->node->stat($from) !== null) {
            $this->putAside($step, $step->data['old'] ?? []);
            $new = [];
            for ($folder = Node::parent($step->path); $folder !== '' && $this->node->stat($folder) === null; $folder = Node::parent($folder)) {
                $new[] = $folder;
            }
            if ($new !== []) {
                $step->note(['new' => $new]);
            }
            $this->node->move($from, $step->path);
        } elseif ($this->node->stat($step->path) === null) {
            throw new Trouble('missing', ['name' => basename($step->path)]);
        }
        if ($sha1 !== null || ($step->data['origin'] ?? null) !== null) {
            $there = $this->node->stat($step->path);
            Known::keep($this->change->server_id, $step->path, ['size' => $there['size'] ?? 0, 'modified' => $there['modified'] ?? '', 'sha1' => $sha1, 'about' => $about, 'origin' => $step->data['origin'] ?? null, 'change_id' => $this->change->id, 'asked_at' => null]);
        }

        return true;
    }

    private function incoming(Step $step): string
    {
        return $this->change->home('new/'.$step->id);
    }

    private static function isDirect(Step $step): bool
    {
        $host = strtolower((string) parse_url($step->data['url'], PHP_URL_HOST));

        return ($step->data['sums'] ?? []) !== [] && ($step->data['pull'] ?? null) !== false && in_array($host, self::DIRECT, true);
    }

    /** Lets the node fetch up to three files side by side, as many as Wings allows. @param array<Step> $steps */
    private function ahead(array $steps): void
    {
        foreach ($steps as $step) {
            if ($step->act !== 'put' || ! self::isDirect($step) || isset($step->data['pull']) || isset($step->data['ready'])) {
                continue;
            }
            // Wings follows redirects by itself. It gets the last address of a known place, or the file goes through the panel.
            $url = Outside::last($step->data['url'], self::DIRECT);
            if ($url === null) {
                $step->note(['pull' => false]);

                continue;
            }
            try {
                $this->node->delete($this->incoming($step));
                $step->note(['pull' => $this->node->pull($url, $this->incoming($step)), 'since' => time()]);
            } catch (Trouble) {
                // Fetching from outside can be switched off on a node, or be limited to some addresses.
                $step->note(['pull' => false]);
            }
        }
    }

    private function put(Step $step): bool
    {
        if (isset($step->data['ready'])) {
            return $this->place($step, $this->incoming($step), $step->data['ready'], $step->data['self'] ?? null);
        }
        $temp = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
        try {
            $sums = null;
            if (self::isDirect($step)) {
                while ($this->node->pulling($step->data['pull'])) {
                    if (time() - $step->data['since'] > 1800) {
                        throw new Trouble('silent', ['name' => (string) parse_url($step->data['url'], PHP_URL_HOST)]);
                    }
                    if ($this->late()) {
                        return false;
                    }
                    usleep(150000);
                }
                $there = $this->node->stat($this->incoming($step));
                if ($there !== null && ($step->data['size'] === 0 || $there['size'] === $step->data['size'])) {
                    $sums = $this->node->fetch($this->incoming($step), $temp, Limits::bytes($this->change->server), $this->left());
                } else {
                    $this->node->delete($this->incoming($step));
                    $step->note(['pull' => false]);
                }
            }
            if ($sums === null) {
                $sums = Outside::save($step->data['url'], $temp, Limits::bytes($this->change->server), $this->left(), ['Accept' => '*/*'], ($step->data['pack'] ?? false) ? Pack::HOSTS : null);
                $this->check($step, $sums);
                $this->look($step, $temp);
                $this->node->send($temp, $this->incoming($step), $this->left());
            } else {
                $this->check($step, $sums);
            }
            $step->note(['ready' => $sums['sha1'], 'self' => $this->look($step, $temp)]);
        } finally {
            @unlink($temp);
        }

        return $this->place($step, $this->incoming($step), $step->data['ready'], $step->data['self']);
    }

    /** @param array<string, int|string> $sums */
    private function check(Step $step, array $sums): void
    {
        foreach ($step->data['sums'] ?? [] as $kind => $sum) {
            if (! isset($sums[$kind]) || ! hash_equals(strtolower((string) $sum), (string) $sums[$kind])) {
                $this->node->delete($this->incoming($step));
                throw new Trouble('sum', ['name' => $step->data['title']]);
            }
        }
    }

    /** Is it what its name says? A page that asks to sign in, saved as a .jar, would only stop the server. */
    private function look(Step $step, string $temp): ?array
    {
        $ending = strtolower(pathinfo($step->path, PATHINFO_EXTENSION));
        if ($ending === 'cs') {
            $text = (string) file_get_contents($temp, length: 40000);
            if (! mb_check_encoding($text, 'UTF-8') && ! str_contains($text, 'class ') || preg_match('/^\s*</', $text)) {
                throw new Trouble('odd', ['name' => $step->data['title']]);
            }

            return Shelf::script($text);
        }
        if (! in_array($ending, ['jar', 'zip'], true)) {
            return null;
        }

        return Jar::about($temp) ?? throw new Trouble('odd', ['name' => $step->data['title']]);
    }

    private function entry(Step $step): bool
    {
        if (isset($step->data['ready'])) {
            return $this->place($step, $this->incoming($step), $step->data['ready'] ?: null, null);
        }
        $temp = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
        try {
            Pack::copy($this->fetchPack(), $step->data['at'], $step->data['size'], $temp);
            $this->node->send($temp, $this->incoming($step), $this->left());
            $step->note(['ready' => str_ends_with(strtolower($step->path), '.jar') ? (string) sha1_file($temp) : '']);

            return $this->place($step, $this->incoming($step), $step->data['ready'] ?: null, null);
        } finally {
            @unlink($temp);
        }
    }

    /** The pack may be gone after a restart of the panel, so it is simply fetched again; its checksum says that it is the same one. */
    private function fetchPack(): string
    {
        $path = $this->change->pack();
        if (! is_file($path)) {
            $about = $this->change->about['pack'];
            $sums = Outside::save($about['url'], "$path.part", Shelf::limit() * 5, $this->left(), hosts: Pack::HOSTS);
            foreach ($about['sums'] as $kind => $sum) {
                if (! hash_equals(strtolower((string) $sum), (string) ($sums[$kind] ?? ''))) {
                    @unlink("$path.part");
                    throw new Trouble('sum', ['name' => $this->change->about['title']]);
                }
            }
            rename("$path.part", $path);
        }

        return $path;
    }

    private function read(): ?int
    {
        $server = $this->change->server;
        $review = Pack::open($this->fetchPack())->review($this->change, Setup::of($server, $this->node), $this->node);
        $this->change->update(['status' => 'review', 'tries' => 0, 'about' => array_merge($this->change->about, ['review' => $review])]);

        return null;
    }

    /** A zip that becomes a folder of its own below the plugins (Valheim). */
    private function unpack(Step $step): bool
    {
        if (! isset($step->data['ready'])) {
            $temp = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
            try {
                $sums = Outside::save($step->data['url'], $temp, Limits::bytes($this->change->server), $this->left());
                foreach (Bundle::entries($temp) as $path => $entry) {
                    $file = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
                    try {
                        Pack::copy($temp, $entry['at'], $entry['size'], $file);
                        $this->node->send($file, $this->incoming($step)."/$path", $this->left());
                    } finally {
                        @unlink($file);
                    }
                }
                $step->note(['ready' => $sums['sha1']]);
            } finally {
                @unlink($temp);
            }
        }

        return $this->place($step, $this->incoming($step), $step->data['ready'], null);
    }

    private function rename(Step $step): bool
    {
        $to = $step->data['to'];
        if ($this->node->stat($step->path) !== null) {
            $this->node->move($step->path, $to);
        }
        $this->follow($step->path, $to);

        return true;
    }

    private function follow(string $from, string $to): void
    {
        $row = Known::drop($this->change->server_id, $from);
        $there = $this->node->stat($to);
        if ($row !== null && $there !== null) {
            Known::keep($this->change->server_id, $to, ['size' => $there['size'], 'modified' => $there['modified']] + $row);
        }
    }

    private function lines(Step $step): bool
    {
        $text = $this->node->text($step->path) ?? '';
        if (! isset($step->data['was'])) {
            $now = Properties::read($text);
            $step->note(['was' => array_map(fn (string $key): array => [$key, $now[$key] ?? null], array_keys($step->data['set']))]);
        }
        $this->node->write($step->path, Properties::change($text, $step->data['set']));

        return true;
    }

    /** A change that stopped may have stopped inside of a step: the old file already aside, the new one not there yet. */
    private function settleHalf(): void
    {
        $step = $this->change->steps()->where('done', false)->first();
        if ($step === null || $step->data === []) {
            return;
        }
        $placed = isset($step->data['ready']) && $this->node->stat($this->incoming($step)) === null && $this->node->stat($step->path) !== null;
        if ($placed || in_array($step->act, ['rename', 'lines'], true)) {
            $this->takeBack($step);
        } elseif (isset($step->data['was'])) {
            $this->restore($step);
        }
        $step->update(['data' => array_diff_key($step->data, ['was' => 1, 'ready' => 1])]);
    }

    private function takeBack(Step $step): void
    {
        if ($step->act === 'backup') {
            return;
        }
        if ($step->act === 'rename') {
            if ($this->node->stat($step->path) === null && $this->node->stat($step->data['to']) !== null) {
                $this->node->move($step->data['to'], $step->path);
            }
            $this->follow($step->data['to'], $step->path);

            return;
        }
        if ($step->act === 'lines') {
            $text = $this->node->text($step->path) ?? '';
            $now = Properties::read($text);
            // What somebody has changed since then is theirs and stays.
            $back = array_filter($step->data['was'] ?? [], fn (array $line): bool => ($now[$line[0]] ?? null) === $step->data['set'][$line[0]]);
            $this->node->write($step->path, Properties::change($text, array_column($back, 1, 0)));

            return;
        }
        $gone = $this->change->home("undone/{$step->path}");
        if ($step->act !== 'aside' && $this->node->stat($gone) === null && $this->node->stat($step->path) !== null) {
            $this->node->move($step->path, $gone);
            Known::drop($this->change->server_id, $step->path);
        }
        $this->restore($step);
        foreach ($step->data['new'] ?? [] as $folder) {
            if (($this->node->stat($folder)['folder'] ?? false) && $this->node->folder($folder) === []) {
                $this->node->delete($folder);
            }
        }
    }

    /** Old files go back to where they were, unless something else is there by now. */
    private function restore(Step $step): void
    {
        foreach ($step->act === 'aside' ? [$step->path] : ($step->data['old'] ?? []) as $path) {
            $kept = $this->change->home("old/$path");
            if ($this->node->stat($kept) === null) {
                continue;
            }
            $this->node->move($kept, $path);
            $row = $step->data['was'][$path] ?? null;
            if ($row !== null) {
                $there = $this->node->stat($path);
                Known::keep($this->change->server_id, $path, ['size' => $there['size'] ?? 0, 'modified' => $there['modified'] ?? ''] + $row);
            }
        }
    }
}
