<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Exceptions\Service\Backup\TooManyBackupsException;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;
use Versions\Refused;
use Versions\SourceDown;
use Versions\Versions;

/**
 * Carries out the steps of a change. A new file is first brought into the change's own folder on the server and checked there;
 * only then the old one is put aside and the new one moved to its place. Stopped anywhere, the next run goes on from the same point.
 */
final class Worker
{
    /** Where the node may fetch by itself: well known places, and only files whose checksum is known. Everything else goes through the panel. */
    private const array DIRECT = ['cdn.modrinth.com', 'hangarcdn.papermc.io', 'download.geysermc.org', ...Pack::HOSTS, ...Pack::CURSE];

    /** Seconds after which no new step is begun. */
    private const int SPAN = 25;

    private const int TRIES = 4;

    /** So many small files, and so many bytes of them, go to the node together. */
    private const int MANY = 400;

    private const int MANY_BYTES = 12 * 1024 * 1024;

    /** Seconds until a server that does not stop, or does not come up, is given up. Large packs need many minutes for their first start. */
    private const int STOP = 180;

    /** Seconds after which a server that was still loading is told to stop once more. */
    private const int AGAIN = 30;

    private const int PATIENCE = 45;

    private const int BACKUP = 900;

    private const int START = 1500;

    private const int ANSWER = 120;

    /** So often one step may be begun when the worker dies in it: once more, because the panel may only have been restarted. Reading a pack is not begun again by itself. */
    private const int BEGINS = 2;

    private readonly Node $node;

    private readonly float $began;

    /** So many of the next files are not worth a look for more to go with them. */
    private int $alone = 0;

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
            if (Cache::increment($tried) > ($this->change->status === 'reading' ? 1 : self::BEGINS)) {
                throw new Trouble('unknown');
            }
            $wait = match ($this->change->status) {
                'reading' => $this->read(),
                'waiting', 'running' => $this->forward(),
                'undoing' => $this->back(),
                default => null,
            };
            // A pack that was only read has touched nothing: stopping it means that it is gone.
            if ($this->change->status === 'review' && $this->change->halted() !== null) {
                @unlink($this->change->pack());
                @unlink($this->change->side());
                $this->change->dropSent();
                $this->change->delete();
                $wait = null;
            }
        } catch (Trouble $trouble) {
            $wait = $this->stumble($trouble);
        } catch (Throwable $throwable) {
            report($throwable);
            $wait = $this->stumble(new Trouble('unknown'));
        } finally {
            // Whoever comes here is alive.
            Cache::forget("market:tried:{$this->change->id}");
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
        $this->hold(false);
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
        if ($this->halted()) {
            return 0;
        }
        if ($this->change->kind === 'addons' && ! $this->change->steps()->exists()) {
            $this->change->plan((new Addons($this->change->server, $this->node))->steps(AddonPack::open($this->sent(), $this->change->about['title'])->packs(), $this->change->about['agreed']));
        }
        if ($this->change->kind === 'pack' && ! $this->change->steps()->exists()) {
            $this->change->plan($this->pack()->steps($this->change, Setup::of($this->change->server, $this->node), $this->node, $this->change->about['agreed']));
        }
        $this->hold(true);
        $this->change->update(['status' => 'running', 'trouble' => null, 'about' => ['steps' => $this->change->about['steps'] ?? $this->change->steps()->count()] + $this->change->about]);
        while (($some = $this->change->steps()->where('done', false)->limit(20)->get())->isNotEmpty()) {
            foreach ($some as $at => $step) {
                if ($this->halted()) {
                    return 0;
                }
                if ($this->late()) {
                    $this->change->touch();

                    return 0;
                }
                if (($step->act === 'entry' && $this->many()) || ($step->act === 'aside' && $this->manyAside())) {
                    Cache::forget("market:tried:{$this->change->id}");

                    continue 2;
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

    /** Has a person stopped it? Then the next run goes the way back. */
    private function halted(): bool
    {
        $by = $this->change->halted();
        if ($by === null) {
            return false;
        }
        $this->change->update(['status' => 'undoing', 'tries' => 0, 'trouble' => null, 'about' => ['back_by' => $by, 'stopped' => true] + $this->change->about]);

        return true;
    }

    /** Files can be put back while the server runs as long as it was not stopped for this change: then it still runs with the old ones. */
    private function untouched(): bool
    {
        $stop = $this->change->steps()->where('act', 'stop')->first();

        return $stop !== null && ! $stop->done && ! Cache::has("market:stopping:{$this->change->id}");
    }

    private function back(): ?int
    {
        $this->hold(true);
        if ($this->change->whole() && ! $this->untouched() && ! $this->offline()) {
            return 3;
        }
        if (! $this->settleHalf()) {
            $this->change->touch();

            return 3;
        }
        while (($some = $this->change->steps()->reorder('place', 'desc')->where('done', true)->limit(20)->get())->isNotEmpty()) {
            foreach ($some as $step) {
                if ($this->late()) {
                    $this->change->touch();

                    return 0;
                }
                if (($step->act === 'entry' && $this->manyBack($this->plain(true))) || ($step->act === 'aside' && $this->manyAsideBack())) {
                    Cache::forget("market:tried:{$this->change->id}");

                    continue 2;
                }
                if (! $this->takeBack($step)) {
                    $this->change->touch();

                    return 3;
                }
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
        @unlink($this->change->side());
        $this->change->dropSent();
        Setup::forget($this->change->server);
        $this->hold(false);
        if ($this->change->steps()->where('act', 'lines')->exists()) {
            Merged::settle($this->change->server, new Node($this->change->server));
        }
        if ($this->change->kind === 'unpack') {
            // With it go its older versions and packs it had replaced: none of them is there again because the newest is gone.
            $status === 'done'
                ? Packed::query()->where('server_id', $this->change->server_id)->whereNull('gone_by')->where('id', '<=', $this->change->about['pack_id'] ?? 0)->update(['gone_by' => $this->change->id])
                : Packed::query()->where('server_id', $this->change->server_id)->where('gone_by', $this->change->id)->update(['gone_by' => null]);
        }
        // It ran before, so after taking everything back it runs again, unless whoever took it back may not start it.
        $by = User::query()->find($this->change->about['back_by'] ?? null);
        if ($status === 'undone' && ($this->change->about['was_running'] ?? false) && ! $this->untouched() && ($by === null || $by->can('control.start', $this->change->server))) {
            $this->change->about = ['started' => time()] + $this->change->about;
            rescue(fn () => $this->node->power('start'));
        }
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
            'stop' => $this->stop($step),
            'software' => $this->software($step),
            'book' => $this->book(),
            'start' => $this->start($step),
            'port' => $this->port($step),
            'home' => $this->homeOf($step),
            'yaml' => $this->yaml($step),
            'cross' => $this->cross($step),
            'ask' => $this->asks($step),
            'addon' => $this->addon($step),
            'stack' => $this->stack($step),
            'level' => $this->level($step),
            'merge' => $this->merge($step),
            default => throw new Trouble('unknown'),
        };
    }

    private function backup(Step $step): bool
    {
        if (! isset($step->data['backup'])) {
            try {
                $step->note(['backup' => app(InitiatesBackups::class)->initiate($this->change->server, mb_substr((string) $step->data['name'], 0, 100))->uuid]);
            } catch (TooManyBackupsException|TooManyRequestsHttpException) {
                throw new Trouble('backups');
            }

            return false;
        }
        $backup = Backup::query()->where('server_id', $this->change->server_id)->where('uuid', $step->data['backup'])->first();
        // A node that was restarted in the middle never says a word about it again. Large servers get their time: two minutes for each GB.
        $lost = $backup !== null && $backup->completed_at === null && $backup->created_at->diffInSeconds(now()) > max(self::BACKUP, intdiv($this->node->status()['disk'], 1024 ** 3) * 120);
        if ($backup === null || $lost || ($backup->completed_at !== null && ! $backup->is_successful)) {
            // Going on makes a new one.
            $step->note(['backup' => null]);
            throw new Trouble('backup');
        }

        return $backup->completed_at !== null;
    }

    private function hold(bool $on): void
    {
        if (! $this->change->whole() || Versioned::there() !== 'yes') {
            return;
        }
        $on ? Versions::hold($this->change->server, Move::BY, 30) : Versions::release($this->change->server, Move::BY);
    }

    private function stop(Step $step): bool
    {
        return $this->offline();
    }

    /** Asks the server to stop, once, and says whether it is off. Nobody is thrown out by force: that can damage a world. */
    private function offline(): bool
    {
        $asked = "market:stopping:{$this->change->id}";
        ['state' => $state, 'uptime' => $uptime] = $this->node->status();
        if ($state === 'offline') {
            Cache::forget($asked);

            return true;
        }
        [$since, $loading, $last] = (Cache::get($asked) ?? [null, false]) + [2 => 0];
        if ($since !== null && $uptime > 0 && time() - $uptime > $since + 5) {
            [$since, $loading, $last] = [null, false, 0]; // it was asked before, but has been started anew since then
        }
        if ($since === null) {
            $this->node->power('stop');
            Cache::put($asked, [time(), $state === 'starting', time()], 3600);
        } elseif ($loading && time() - $since > self::PATIENCE && $this->neverUp()) {
            $this->node->power('kill');
        } elseif (time() - $since > self::STOP) {
            Cache::forget($asked);
            throw new Trouble('stop');
        } elseif ($loading && time() - $last > self::AGAIN) {
            // A game that is still loading answers "stop" with an error and goes on: it is told again until it hears.
            $this->node->power('stop');
            Cache::put($asked, [$since, true, time()], 3600);
        }

        return false;
    }

    /**
     * A pack that hangs while it loads hears no "stop", and that is when people want everything back. It may be ended the hard way only
     * where nothing can be lost: it was never up, and the world it has open is a copy that goes away with it.
     */
    private function neverUp(): bool
    {
        $steps = $this->change->steps()->whereIn('act', ['software', 'start'])->get()->keyBy('act');
        // It fell while it started and only hangs there: there is nothing left to save.
        if (($this->change->about['fell'] ?? false) && isset($steps->get('start')?->data['down'])) {
            return true;
        }

        return $this->change->status === 'undoing' && ($steps->get('start')?->data['ran'] ?? null) === false
            && $steps->get('software')?->done === true && in_array($steps->get('software')->data['want']['world'] ?? null, ['along', 'fresh'], true);
    }

    /** The other software is a change of Versions: with its own checks, and the rights of the person who agreed to it. */
    private function software(Step $step): bool
    {
        if (! $this->offline()) {
            return false;
        }
        if (! isset($step->data['id'])) {
            $back = $step->data['back'] ?? null;
            $this->asked($step, 'id', fn (User $user): int => $back !== null && Versions::undoable($this->change->server, $back)
                ? Versions::back($this->change->server, $user, $back, Move::BY)
                : Versions::begin($this->change->server, $user, $step->data['want'], Move::BY));

            return false;
        }
        if (! $this->arrived($step, 'id')) {
            return false;
        }
        Setup::forget($this->change->server);

        return true;
    }

    /** Waits for a change of Versions. When it fails, the server is as before and our step has not happened. */
    private function arrived(Step $step, string $key): bool
    {
        $now = Versions::look($this->change->server, $step->data[$key]);
        if (($now['status'] ?? null) === 'running') {
            return false;
        }
        if (($now['status'] ?? null) !== 'done') {
            $step->note([$key => null]);
            throw new Trouble('software', ['reason' => (string) ($now['reason'] ?? '')]);
        }

        return true;
    }

    /**
     * Asks Versions for a change and keeps its number.
     *
     * @param  callable(User): int  $do
     */
    private function asked(Step $step, string $key, callable $do): void
    {
        if (Versioned::there() !== 'yes') {
            throw new Trouble('versions_'.Versioned::there());
        }
        $user = User::query()->find($this->change->about['back_by'] ?? $this->change->user_id) ?? throw new Trouble('software_rights');
        try {
            $step->note([$key => $do($user)]);
        } catch (Refused $refused) {
            if ($refused->getMessage() === 'reading') {
                return; // it looks at the server file first: asked again in a moment
            }
            $key = "ext-versions::ui.stops.{$refused->getMessage()}";
            throw new Trouble('software', ['reason' => trans()->has($key) ? (string) __($key, [], $user->language) : '']);
        } catch (SourceDown) {
            throw new Trouble('silent', ['name' => 'Versions']);
        } catch (HttpException) {
            throw new Trouble('software_rights');
        }
    }

    /** Before the first start, which rewrites many settings: what came, and what was there before it. */
    private function book(): bool
    {
        $about = $this->change->about;
        $before = Packed::current($this->change->server);
        $base = $before !== null && $before->about['project'] === ($about['project'] ?? null) ? $before : null;
        $steps = $this->change->steps()->whereIn('act', ['software', 'rename'])->get();
        $software = $steps->firstWhere('act', 'software');
        $from = $software === null ? null : Versions::look($this->change->server, $software->data['id'])['from'] ?? null;
        Packed::query()->updateOrCreate(['change_id' => $this->change->id], ['server_id' => $this->change->server_id, 'files' => $this->pack()->brought($this->change, $base, $this->node), 'about' => [
            'source' => $about['source'] ?? 'modrinth', 'project' => $about['project'], 'version' => $about['version'] ?? '', 'number' => $about['number'], 'title' => $about['title'], 'icon' => $about['picture'] ?? null,
            'game' => $about['review']['game'], 'loader' => $about['review']['loader'],
            // The way back leads to what ran before the first pack, however often it was updated since.
            'before' => $before?->about['before'] ?? $from,
            'software' => isset($before?->about['before']) ? null : $software?->data['id'],
            'folders' => $before?->about['folders'] ?? $steps->where('act', 'rename')->map(fn (Step $one): array => [$one->path, $one->data['to']])->values()->all(),
        ]]);

        return true;
    }

    /** How many reports of a crash lie on the server. */
    private function reports(): int
    {
        return count((new Node($this->change->server))->folder('crash-reports'));
    }

    /** Watched until the server is really up. A machine that starts it again after a crash is not taken for a start that worked. */
    private function start(Step $step): bool
    {
        $now = $this->node->status();
        if (! isset($step->data['sent'])) {
            $setup = Setup::of($this->change->server, $this->node);
            // Proxies do not ask for it, and Bedrock Dedicated Server asks where it is downloaded.
            if ($setup->about()['game'] === 'minecraft' && ! (new Move($this->change->server, $this->change->user ?? new User, $setup, $this->node))->eula()) {
                // The yes to Mojang's licence belongs to a person. The panel asks for it in the console.
                $this->change->update(['about' => ['note' => 'eula'] + $this->change->about]);

                return true;
            }
            $mark = ($this->change->about['guard'] ?? false) ? Since::mark($this->change->server, $this->jars(...)) : null;
            if ($now['state'] === 'offline') {
                $this->change->update(['about' => ['started' => time()] + $this->change->about]);
                $this->node->power('start');
            }
            $guard = $this->change->about['guard'] ?? false;
            $step->note(['sent' => time(), 'seen' => false, 'up' => 0, 'ran' => false, 'reports' => $this->reports(), 'fell' => null, 'down' => null,
                'mark' => $guard ? $mark : null, 'begun' => $guard ? Since::begun() : null]);

            return false;
        }
        $since = time() - $step->data['sent'];
        // An egg whose line for "up" does not fit its software never says running. A port that answers as Bedrock says it as well.
        if ($now['state'] === 'running' || $now['state'] === 'starting' && $since > 10 && $this->change->kind === 'crossplay' && (Crossplay::of($this->change->server)?->check($this->change->server)['ok'] ?? false)) {
            $step->note(['ran' => true]);

            return true;
        }
        if (isset($step->data['down'])) {
            return $this->fell($step);
        }
        // Forge may write down why it gave up and then hang for ever. A minute later it is still not up: that is no slow start.
        if ($now['state'] !== 'offline' && ($step->data['fell'] ?? null) === null && $this->reports() > ($step->data['reports'] ?? PHP_INT_MAX)) {
            $step->note(['fell' => time()]);
        }
        $hangs = isset($step->data['fell']) && time() - $step->data['fell'] > 60;
        if ($hangs || ($now['state'] === 'offline' ? $step->data['seen'] || $since > 60 : $now['uptime'] + 5 < $step->data['up'])) {
            $lines = rescue(fn (): array => $this->node->logs(100), [], false);
            $this->change->update(['about' => ['said' => Since::said($lines)] + $this->change->about]);
            $step->note(['down' => time(), 'was_up' => Since::wasUp($lines)]);

            return $this->fell($step);
        }
        if ($since > self::START) {
            $step->note(['ran' => null]); // some eggs never say that they are up: somebody may be playing
            $this->change->update(['about' => ['note' => 'slow'] + $this->change->about]);

            return true;
        }
        if ($now['state'] !== 'offline') {
            $step->note(['seen' => true, 'up' => $now['uptime']]);
        }

        return false;
    }

    /** It did not come up. Only what was asked to do so takes itself back, and only when nobody has touched the server since: what people did is theirs. */
    private function fell(Step $step): bool
    {
        $why = null;
        if ($this->change->about['guard'] ?? false) {
            // Until the node has told what people did in the console and over SFTP nobody knows whether somebody has.
            if (time() - $step->data['down'] < Since::TELLS) {
                return false;
            }
            $why = match (true) {
                ! isset($step->data['mark'], $step->data['begun']) => 'person',
                $step->data['was_up'] ?? false => 'up',
                default => Since::touched($this->change->server, $this->jars(...), $step->data['mark'], $step->data['begun']),
            };
            if ($why === null) {
                $this->change->update(['status' => 'undoing', 'tries' => 0, 'about' => ['fell' => true, 'back_by' => $this->change->user_id] + $this->change->about]);
                $log = Activity::event('market:fell')->subject($this->change->server)->property(['names' => implode(', ', array_slice($this->change->about['names'] ?? [], 0, 10))]);
                ($this->change->user === null ? $log : $log->actor($this->change->user))->log();

                return false;
            }
        }
        $this->change->update(['about' => ['stays' => $why] + $this->change->about]);
        $step->note(['sent' => null, 'down' => null]);
        $this->offline();
        throw new Trouble('crashed');
    }

    /** @return array<string, array{size: int, changed: string}> */
    private function jars(string $folder): array
    {
        return array_map(fn (array $one): array => ['size' => (int) $one['size'], 'changed' => $one['modified']], (new Node($this->change->server))->folder($folder));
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
                    $sums = $this->node->fetch($this->incoming($step), $temp, $this->most($step), $this->left());
                } else {
                    $this->node->delete($this->incoming($step));
                    $step->note(['pull' => false]);
                }
            }
            if ($sums === null) {
                $sums = Outside::save($step->data['url'], $temp, $this->most($step), $this->left(), ['Accept' => '*/*'], match ($step->data['pack'] ?? false) { false => null, 'curseforge' => Pack::CURSE, default => Pack::HOSTS });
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

    /** What comes with crossplay is chosen by us, not by a person: the plan's largest file is not meant for it. */
    private function most(Step $step): int
    {
        return ($step->data['free'] ?? false) ? 128 * 1024 * 1024 : Limits::bytes($this->change->server);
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

    /**
     * The next files out of the pack that are new and need nothing else, so that they can go or come back together.
     *
     * @return Collection<int, Step>
     */
    private function plain(bool $done): Collection
    {
        if ($this->alone-- > 0) {
            return collect();
        }
        $this->alone = 0;
        $bytes = 0;
        $found = $this->change->steps()->reorder('place', $done ? 'desc' : 'asc')->where('done', $done)->where('act', 'entry')->limit(self::MANY)->get()
            ->filter(fn (Step $step): bool => ($step->data['old'] ?? []) === [] && ($done || ! isset($step->data['ready'])) && ! str_ends_with(strtolower($step->path), '.jar'))
            ->takeWhile(function (Step $step) use (&$bytes, $done): bool {
                return $done || ($bytes += $step->data['size']) <= self::MANY_BYTES;
            })->values();
        $this->alone = $found->count() < 5 ? 100 : 0;

        return $found;
    }

    /** Packs bring thousands of small settings. The node unpacks them in one go instead of taking them one by one. False: nothing done, they go one by one. */
    private function many(): bool
    {
        if ($this->change->about['single'] ?? false) {
            return false;
        }
        $begun = $this->change->about['many'] ?? null;
        // The first line of defence is the list itself: it is written down before a file is there, so that a stop in the middle leaves nothing behind.
        $steps = $begun !== null ? $this->change->steps()->whereIn('id', $begun)->get() : $this->plain(false)->filter(fn (Step $step): bool => $this->node->stat($step->path) === null)->values();
        if ($begun === null) {
            $side = $steps->first()?->data['side'] ?? false;
            $steps = $steps->filter(fn (Step $step): bool => ($step->data['side'] ?? false) === $side)->values();
            if ($steps->count() < 5) {
                $this->alone = max($this->alone, 100);

                return false;
            }
            $folders = [];
            foreach ($steps as $step) {
                $new = [];
                for ($folder = Node::parent($step->path); $folder !== '' && ! isset($folders[$folder]) && $this->node->stat($folder) === null; $folder = Node::parent($folder)) {
                    $folders[$folder] = true;
                    $new[] = $folder;
                }
                $new === [] || $step->note(['new' => $new]);
            }
            $this->change->update(['about' => ['many' => $steps->pluck('id')->all()] + $this->change->about]);
        }
        $zip = $this->change->home('new/many.zip');
        $temp = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
        try {
            Pack::gather(($steps->first()->data['side'] ?? false) ? $this->fetch($this->change->side(), $this->change->about['side']) : $this->fetchPack(), $steps->map(fn (Step $step): array => ['path' => $step->path, 'at' => $step->data['at'], 'size' => $step->data['size']])->all(), $temp);
            $this->node->send($temp, $zip, $this->left());
            $this->node->unpack($zip, $this->left());
            $this->node->delete($zip);
            $odd = $steps->first(fn (Step $step): bool => ($this->node->stat($step->path)['size'] ?? null) !== $step->data['size']);
            if ($odd !== null) {
                throw new Trouble('missing', ['name' => basename($odd->path)]);
            }
        } catch (Trouble $trouble) {
            if ($trouble->why === 'space') {
                throw $trouble;
            }
            // A node that cannot unpack, or a file it does not let through: one by one then, where the fault has a name.
            $this->node->deleteAll([$zip, ...$steps->pluck('path')]);
            $this->change->update(['about' => ['single' => true] + array_diff_key($this->change->about, ['many' => 1])]);

            return false;
        } finally {
            @unlink($temp);
        }
        $this->change->steps()->whereIn('id', $steps->pluck('id'))->update(['done' => true]);
        $this->change->update(['about' => array_diff_key($this->change->about, ['many' => 1])]);

        return true;
    }

    /** @param Collection<int, Step> $steps */
    private function manyBack(Collection $steps): bool
    {
        if ($steps->count() < 5) {
            return false;
        }
        $free = $steps->filter(fn (Step $step): bool => $this->node->stat($this->change->home("undone/{$step->path}")) === null);
        $this->node->moveAll($free->mapWithKeys(fn (Step $step): array => [$step->path => $this->change->home("undone/{$step->path}")])->all());
        $this->sweep($steps);
        $this->change->steps()->whereIn('id', $steps->pluck('id'))->update(['done' => false]);

        return true;
    }

    /** Files Market knows nothing about are put aside together. @return Collection<int, Step> */
    private function unknown(bool $done): Collection
    {
        if ($this->alone-- > 0) {
            return collect();
        }
        $steps = $this->change->steps()->reorder('place', $done ? 'desc' : 'asc')->where('done', $done)->where('act', 'aside')->limit(self::MANY)->get();
        $known = $done ? [] : array_flip(Known::query()->where('server_id', $this->change->server_id)->whereIn('path', $steps->pluck('path'))->pluck('path')->all());
        $found = $steps->filter(fn (Step $step): bool => ! isset($known[$step->path]) && array_filter($step->data['was'] ?? []) === [])->values();
        $this->alone = $found->count() < 5 ? 100 : 0;

        return $found;
    }

    private function manyAside(): bool
    {
        $begun = $this->change->about['moving'] ?? null;
        $steps = $begun !== null ? $this->change->steps()->whereIn('id', $begun)->get() : $this->unknown(false);
        if ($begun === null) {
            if ($steps->count() < 5) {
                return false;
            }
            // Written down first: a stop in the middle knows what to bring back.
            $this->change->update(['about' => ['moving' => $steps->pluck('id')->all()] + $this->change->about]);
        }
        $this->node->moveAll($steps->filter(fn (Step $step): bool => $this->node->stat($this->change->home("old/{$step->path}")) === null)->mapWithKeys(fn (Step $step): array => [$step->path => $this->change->home("old/{$step->path}")])->all());
        $this->change->steps()->whereIn('id', $steps->pluck('id'))->update(['done' => true]);
        $this->change->update(['about' => array_diff_key($this->change->about, ['moving' => 1])]);

        return true;
    }

    private function manyAsideBack(): bool
    {
        $steps = $this->unknown(true);
        if ($steps->count() < 5) {
            return false;
        }
        $this->broughtBack($steps);
        $this->change->steps()->whereIn('id', $steps->pluck('id'))->update(['done' => false]);

        return true;
    }

    /** What lies where an old file was by now stays there, and the old one stays aside. @param Collection<int, Step> $steps */
    private function broughtBack(Collection $steps): void
    {
        $this->node->moveAll($steps->filter(fn (Step $step): bool => $this->node->stat($step->path) === null)->mapWithKeys(fn (Step $step): array => [$this->change->home("old/{$step->path}") => $step->path])->all());
    }

    /** Folders that came with these files go when nothing is left in them, the innermost first. @param Collection<int, Step> $steps */
    private function sweep(Collection $steps): void
    {
        foreach ($steps->flatMap(fn (Step $step): array => $step->data['new'] ?? [])->unique()->sortByDesc(fn (string $folder): int => substr_count($folder, '/')) as $folder) {
            if (($this->node->stat($folder)['folder'] ?? false) && $this->node->folder($folder) === []) {
                $this->node->delete($folder);
            }
        }
    }

    private function entry(Step $step): bool
    {
        if (isset($step->data['ready'])) {
            return $this->place($step, $this->incoming($step), $step->data['ready'] ?: null, null);
        }
        $temp = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
        try {
            Pack::copy(($step->data['side'] ?? false) ? $this->fetch($this->change->side(), $this->change->about['side']) : $this->fetchPack(), $step->data['at'], $step->data['size'], $temp);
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
        return $this->fetch($this->change->pack(), $this->change->about['pack']);
    }

    private function pack(): Pack
    {
        return Pack::open($this->fetchPack(), isset($this->change->about['side']) ? $this->fetch($this->change->side(), $this->change->about['side']) : null)
            ->without($this->change->about['review']['players'] ?? []);
    }

    /** @param array{url: string, sums: array<string, string>} $about */
    private function fetch(string $path, array $about): string
    {
        if (! is_file($path)) {
            $sums = Outside::save($about['url'], "$path.part", Shelf::limit() * 5, $this->left(), hosts: ($this->change->about['source'] ?? '') === 'curseforge' ? Pack::CURSE : Pack::HOSTS);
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
        $addons = $this->change->kind === 'addons';
        $addons ? $this->sent() : $this->fetchPack();
        if (! $this->late() && isset($this->change->about['side'])) {
            $this->fetch($this->change->side(), $this->change->about['side']);
        }
        if ($this->late()) { // The files are here now. Going through them gets a minute of its own.
            $this->change->touch();

            return 0;
        }
        $server = $this->change->server;
        if ($addons) {
            $review = ['contents' => [], 'packs' => (new Addons($server, $this->node))->compare(AddonPack::open($this->sent(), $this->change->about['title'])->packs())];
            $this->change->update(['status' => 'review', 'tries' => 0, 'about' => ['review' => $review] + $this->change->about]);

            return null;
        }
        $review = $this->pack()->review($this->change, Setup::of($server, $this->node), $this->node);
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

    /** Fetches one resource pack after the other into the panel and makes one of them. */
    private function merge(Step $step): bool
    {
        $uuid = $this->change->uuid;
        $parts = [];
        foreach ($step->data['packs'] as $at => $pack) {
            $parts[] = $part = Merged::file($uuid).".$at";
            if (is_file($part)) {
                continue;
            }
            $sums = Outside::save($pack['url'], "$part.new", Merged::most(), $this->left(), hosts: $pack['source'] === 'curseforge' ? Pack::CURSE : Pack::HOSTS);
            foreach ($pack['sums'] as $kind => $sum) {
                if (isset($sums[$kind]) && ! hash_equals(strtolower((string) $sum), (string) $sums[$kind])) {
                    @unlink("$part.new");
                    throw new Trouble('sum', ['name' => $pack['title']]);
                }
            }
            rename("$part.new", $part);

            return false;
        }
        $made = Merger::make($parts, Merged::file($uuid), implode(', ', array_column($step->data['packs'], 'title')));
        array_map(unlink(...), $parts);
        Merged::query()->updateOrCreate(['uuid' => $uuid], ['server_id' => $this->change->server_id, 'packs' => array_map(fn (array $one): array => array_diff_key($one, ['url' => 1, 'sums' => 1]), $step->data['packs'])] + $made);
        $lines = $this->change->steps()->where('act', 'lines')->first();
        $lines->note(['set' => ['resource-pack' => Merged::address($uuid), 'resource-pack-sha1' => $made['sha1']] + $lines->data['set']]);

        return true;
    }

    private function lines(Step $step): bool
    {
        $step->refresh(); // an earlier step may have filled it in
        $text = $this->node->text($step->path) ?? '';
        if (! isset($step->data['was'])) {
            $now = Properties::read($text);
            $step->note(['was' => array_map(fn (string $key): array => [$key, $now[$key] ?? null], array_keys($step->data['set']))]);
        }
        $this->node->write($step->path, Properties::change($text, $step->data['set']));

        return true;
    }

    /** A change that stopped may have stopped inside of a step: the old file already aside, the new one not there yet. */
    private function settleHalf(): bool
    {
        if (isset($this->change->about['moving'])) {
            $this->broughtBack($this->change->steps()->whereIn('id', $this->change->about['moving'])->get());
            $this->change->update(['about' => array_diff_key($this->change->about, ['moving' => 1])]);
        }
        if (isset($this->change->about['many'])) {
            $steps = $this->change->steps()->whereIn('id', $this->change->about['many'])->get();
            $this->node->deleteAll([$this->change->home('new/many.zip'), ...$steps->pluck('path')]);
            $this->sweep($steps);
            $this->change->update(['about' => array_diff_key($this->change->about, ['many' => 1])]);
        }
        $step = $this->change->steps()->where('done', false)->first();
        if ($step === null || $step->data === []) {
            return true;
        }
        if ($step->act === 'software') {
            return $this->settleSoftware($step);
        }
        if (in_array($step->act, ['stop', 'backup', 'book', 'start', 'ask', 'merge'], true)) {
            return true;
        }
        $placed = isset($step->data['ready']) && $this->node->stat($this->incoming($step)) === null && $this->node->stat($step->path) !== null;
        if ($placed || in_array($step->act, ['rename', 'lines', 'port', 'home', 'yaml', 'cross', 'stack', 'level'], true)) {
            $this->takeBack($step);
        } elseif (isset($step->data['was'])) {
            $this->restore($step);
        }
        $step->update(['data' => array_diff_key($step->data, ['was' => 1, 'ready' => 1])]);

        return true;
    }

    /** Stopped while Versions was still at it: it is asked to stop, or its change is taken back when it was too late for that. */
    private function settleSoftware(Step $step): bool
    {
        if (! isset($step->data['id'])) {
            return true;
        }
        $now = Versioned::there() === 'yes' ? Versions::look($this->change->server, $step->data['id']) : null;
        if (($now['status'] ?? null) === 'running') {
            $user = User::query()->find($this->change->about['back_by'] ?? $this->change->user_id);
            $user === null || rescue(fn () => Versions::cancel($this->change->server, $user, $step->data['id']), report: false);

            return false;
        }
        if (($now['status'] ?? null) === 'done') {
            return $this->softwareBack($step);
        }
        $step->note(['id' => null]);

        return true;
    }

    /** Versions keeps one way back. Where that is gone, the software from before is fetched anew. */
    private function softwareBack(Step $step): bool
    {
        if (! isset($step->data['undo'])) {
            $id = $step->data['id'];
            $from = Versioned::there() === 'yes' ? Versions::look($this->change->server, $id)['from'] ?? [] : [];
            $this->asked($step, 'undo', function (User $user) use ($id, $from): int {
                if (Versions::undoable($this->change->server, $id)) {
                    return Versions::back($this->change->server, $user, $id, Move::BY);
                }
                if (! isset($from['software'], $from['version'])) {
                    throw new Trouble('software_back');
                }
                $want = ['software' => $from['software'], 'version' => $from['version'], 'build' => $from['build'] ?? null];
                $older = (Versions::plan($this->change->server, $user, $want + ['world' => 'along'], Move::BY)['worlds'] ?? '') === 'older';

                return Versions::begin($this->change->server, $user, $want + ['world' => $older ? 'fresh' : 'along'], Move::BY);
            });

            return false;
        }
        if (! $this->arrived($step, 'undo')) {
            return false;
        }
        $step->note(['id' => null, 'undo' => null]);
        Setup::forget($this->change->server);

        return true;
    }

    /** False: not finished yet, ask again in a moment. */
    private function takeBack(Step $step): bool
    {
        if ($step->act === 'software') {
            return $this->softwareBack($step);
        }
        if ($step->act === 'book') {
            Packed::query()->where('change_id', $this->change->id)->delete();

            return true;
        }
        if ($step->act === 'start') {
            $step->note(['sent' => null]);

            return true;
        }
        if (in_array($step->act, ['stop', 'backup', 'ask', 'merge'], true)) {
            return true;
        }
        if (in_array($step->act, ['port', 'home', 'yaml', 'cross', 'stack', 'level'], true)) {
            match ($step->act) {
                'port' => $this->portBack($step), 'home' => $this->homeBack($step), 'yaml' => $this->yamlBack($step),
                'cross' => $this->crossBack($step), 'stack' => $this->stackBack($step), default => $this->levelBack($step),
            };

            return true;
        }
        if ($step->act === 'rename') {
            // A folder that was put aside as a whole: what has grown in its place since then is kept beside it.
            if (($step->data['folder'] ?? false) && $this->node->stat($step->path) !== null && $this->node->stat($step->data['to']) !== null) {
                $this->node->move($step->path, "{$step->path}_after_{$this->change->id}");
            }
            if ($this->node->stat($step->path) === null && $this->node->stat($step->data['to']) !== null) {
                $this->node->move($step->data['to'], $step->path);
            }
            $this->follow($step->data['to'], $step->path);

            return true;
        }
        if ($step->act === 'lines') {
            $text = $this->node->text($step->path) ?? '';
            $now = Properties::read($text);
            // What somebody has changed since then is theirs and stays.
            $back = array_filter($step->data['was'] ?? [], fn (array $line): bool => ($now[$line[0]] ?? null) === $step->data['set'][$line[0]]);
            $this->node->write($step->path, Properties::change($text, array_column($back, 1, 0)));

            return true;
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

        return true;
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

    /** The second port: one the server has, or a new one. The number is written down together with the port itself. */
    private function port(Step $step): bool
    {
        $server = $this->change->server;
        if ($step->data['off'] ?? false) {
            DB::transaction(function () use ($step, $server): void {
                $port = Allocation::query()->where('server_id', $server->id)->find($step->data['id']);
                $step->note(['note' => $port?->notes, 'gone' => $port !== null && Port::release($server, $port->id)]);
            });

            return true;
        }
        if (isset($step->data['port'])) {
            return true;
        }
        DB::transaction(function () use ($step, $server): void {
            $port = $step->data['id'] === null ? Port::get($server, 'Bedrock') : (Port::own($server)->get($step->data['id']) ?? throw new Trouble('port_gone'));
            $step->note(['port' => $port->port, 'got' => $port->id, 'own' => $step->data['id'] === null || $step->data['own'], 'fresh' => $step->data['id'] === null]);
        });

        return true;
    }

    private function portBack(Step $step): void
    {
        if ($step->data['off'] ?? false) {
            try {
                ($step->data['gone'] ?? false) && Port::again($this->change->server, $step->data['id'], $step->data['note'] ?? null);
            } catch (Trouble) {
                // Somebody else has it by now, or the server may not have that many. That is no reason to keep everything else from coming back.
                $this->change->update(['about' => ['note' => 'port'] + $this->change->about]);
            }
        } elseif ($step->data['fresh'] ?? false) {
            Port::release($this->change->server, $step->data['got']);
            $step->update(['data' => array_diff_key($step->data, ['port' => 1, 'got' => 1, 'fresh' => 1])]);
        }
    }

    /** A folder the new files will make by themselves: was it there before? */
    private function homeOf(Step $step): bool
    {
        isset($step->data['fresh']) || $step->note(['fresh' => $this->node->stat($step->path) === null]);

        return true;
    }

    private function homeBack(Step $step): void
    {
        if (($step->data['fresh'] ?? false) && $this->node->stat($step->path) !== null) {
            $gone = $this->change->home("undone/{$step->path}");
            $this->node->move($step->path, $this->node->stat($gone) === null ? $gone : "$gone.".time());
        }
    }

    private function yaml(Step $step): bool
    {
        $text = $this->node->text($step->path) ?? '';
        if (Nested::read($text) === null || ($text === '' && $this->node->stat($step->path) !== null && $this->node->stat($step->path)['size'] > 0)) {
            throw new Trouble('config');
        }
        $back = $step->data['back'] ?? null;
        // What somebody has changed since then is theirs and stays. Begun once more after a stop, it is the same lines as the first time.
        [$ours, $begun] = [$step->data['ours'] ?? [], $step->data['was'] ?? null];
        $back = $back === null ? null : array_filter($back, fn (string $path): bool => $begun !== null ? array_key_exists(self::carried($text, $path), $begun)
            : ! array_key_exists($path, $ours) || Nested::value($text, self::carried($text, $path)) === $ours[$path], ARRAY_FILTER_USE_KEY);
        $back = $back === null ? null : array_combine(array_map(fn (string $path): string => self::carried($text, $path), array_keys($back)), $back);
        $set = $step->data['set'] ?? [];
        if (isset($set['bedrock.port'])) {
            $port = Allocation::query()->findOrFail($this->change->steps()->where('act', 'port')->get()->firstOrFail(fn (Step $one): bool => isset($one->data['port']))->data['got']);
            $set['bedrock.port'] = $port->port;
            $set['bedrock.signaling.advertise-addresses'] = Port::told($port);
        }
        $paths = array_keys($back ?? $set);
        if (! isset($step->data['was'])) {
            $step->note(['was' => array_combine($paths, array_map(fn (string $path): ?string => Nested::raw($text, $path), $paths))]);
        }
        foreach ($back ?? [] as $path => $raw) {
            $text = Nested::back($text, $path, $raw);
        }
        if ($back !== null && Nested::read($text) === null) {
            return true; // rather our lines in it than a file nobody can read
        }
        $text = $back === null ? Nested::change($text, $set) : $text;
        $step->note(['now' => array_combine($paths, array_map(fn (string $path): mixed => Nested::value($text, $path), $paths))]);
        $this->node->write($step->path, $text);

        return true;
    }

    /** Newer Geyser calls the way to the Java side "java" and carries what stood under "remote" over by itself. */
    private static function carried(string $text, string $path): string
    {
        return str_starts_with($path, 'remote.') && Nested::value($text, 'java') !== null ? 'java.'.substr($path, 7) : $path;
    }

    /** What somebody has changed since then is theirs and stays. */
    private function yamlBack(Step $step): void
    {
        $text = $this->node->text($step->path);
        if ($text === null || ! isset($step->data['was'], $step->data['now'])) {
            return;
        }
        foreach ($step->data['was'] as $path => $raw) {
            $here = self::carried($text, $path);
            if (Nested::value($text, $here) === $step->data['now'][$path]) {
                $text = Nested::back($text, $here, $raw);
            }
        }
        if (Nested::read($text) !== null) {
            $this->node->write($step->path, $text);
        }
    }

    /** What is there now is written down, so that exactly this can be taken off again. */
    private function cross(Step $step): bool
    {
        $id = $this->change->server_id;
        $row = Crossplay::query()->where('server_id', $id)->first();
        array_key_exists('was', $step->data) || $step->note(['was' => $row?->about]);
        if ($step->data['off'] ?? false) {
            $row?->delete();
            Look::cross($this->change->server, 0);

            return true;
        }
        $steps = $this->change->steps()->whereIn('act', ['port', 'home', 'yaml'])->get();
        $port = $steps->firstOrFail(fn (Step $one): bool => $one->act === 'port' && isset($one->data['port']))->data;
        $yaml = $steps->firstOrFail(fn (Step $one): bool => $one->act === 'yaml');
        $files = [];
        foreach ($step->data['about']['files'] as $role => $file) {
            $files[$role] = $file + ['size' => $this->node->stat($file['path'])['size'] ?? 0];
        }
        $before = $step->data['was'];
        Crossplay::query()->updateOrCreate(['server_id' => $id], ['about' => [
            'platform' => $step->data['about']['platform'], 'files' => $files, 'port' => ['id' => $port['got'], 'number' => $port['port'], 'own' => $port['own']],
            'folders' => array_values(array_unique([...($before['folders'] ?? []), ...$steps->filter(fn (Step $one): bool => $one->act === 'home' && $one->data['fresh'])->pluck('path')->all()])),
            // The first time counts: later on our own lines are what was there before.
            'config' => ['path' => $yaml->path, 'was' => ($before['config']['was'] ?? []) + $yaml->data['was'], 'now' => $yaml->data['now'] + ($before['config']['now'] ?? [])], 'check' => null,
        ]]);
        Look::cross($this->change->server, 0);

        return true;
    }

    private function crossBack(Step $step): void
    {
        if (! array_key_exists('was', $step->data)) {
            return;
        }
        $was = $step->data['was'];
        $rows = Crossplay::query()->where('server_id', $this->change->server_id);
        $was === null ? $rows->delete() : $rows->updateOrCreate(['server_id' => $this->change->server_id], ['about' => ['check' => null] + $was]);
        $step->update(['data' => array_diff_key($step->data, ['was' => 1])]);
    }

    /** Does the port answer as Bedrock? Geyser needs a while after the server is up. A port that stays silent is said, and takes nothing back. */
    private function asks(Step $step): bool
    {
        $row = Crossplay::of($this->change->server);
        if ($row === null || isset($this->change->about['note']) && $this->change->about['note'] === 'eula') {
            return true;
        }
        isset($step->data['since']) || $step->note(['since' => time()]);
        $check = $row->check($this->change->server);
        if (! $check['ok'] && time() - $step->data['since'] < self::ANSWER) {
            return false;
        }
        $check['ok'] || $this->change->update(['about' => ['note' => 'silent'] + $this->change->about]);

        return true;
    }

    /** The archive a person has sent, fetched from the node once more when the panel has lost its copy. */
    private function sent(): string
    {
        $path = $this->change->pack();
        if (! is_file($path)) {
            [$folder, $name] = [$this->change->home('in'), $this->change->about['sent']['name']];
            if ($this->node->stat($folder) === null && $this->node->stat($this->change->about['sent']['folder']) !== null) {
                $this->node->move($this->change->about['sent']['folder'], $folder);
            }
            if ($this->node->stat("$folder/$name") === null) {
                throw new Trouble('missing', ['name' => $name]);
            }
            $this->node->fetch("$folder/$name", "$path.part", Limits::bytes($this->change->server), $this->left());
            rename("$path.part", $path);
        }

        return $path;
    }

    /** One pack: a clean zip of the files we let through goes to the node, never the archive somebody sent. */
    private function addon(Step $step): bool
    {
        if (! isset($step->data['ready'])) {
            $temp = (string) tempnam(sys_get_temp_dir(), Shelf::TEMP);
            $zip = $this->incoming($step).'.zip';
            try {
                AddonPack::open($this->sent(), $this->change->about['title'])->gather($step->data['key'], $this->incoming($step), $temp);
                $this->node->send($temp, $zip, $this->left());
                $this->node->unpack($zip, $this->left());
                $this->node->delete($zip);
                if ($this->node->stat($this->incoming($step).'/manifest.json') === null) {
                    throw new Trouble('missing', ['name' => 'manifest.json']);
                }
                $step->note(['ready' => true]);
            } finally {
                @unlink($temp);
            }
        }

        return $this->place($step, $this->incoming($step), null, null);
    }

    /** Which packs a world loads, and in which order. */
    private function stack(Step $step): bool
    {
        $there = $this->node->stat($step->path);
        $text = $this->node->text($step->path);
        if ($there !== null && $text === null) {
            throw new Trouble('large', ['name' => basename($step->path)]);
        }
        isset($step->data['now']) || $step->note(['was' => $text, 'now' => $step->data['set']]);
        $this->node->write($step->path, $step->data['set']);

        return true;
    }

    private function stackBack(Step $step): void
    {
        if (! isset($step->data['now']) || $this->node->text($step->path) !== $step->data['now']) {
            return;
        }
        $step->data['was'] === null ? $this->node->delete($step->path) : $this->node->write($step->path, $step->data['was']);
        $step->update(['data' => array_diff_key($step->data, ['was' => 1, 'now' => 1])]);
    }

    /** Beta APIs are an experiment of the world. The server writes this file while it runs, so it has to be off. */
    private function level(Step $step): bool
    {
        if (! $this->offline()) {
            return false;
        }
        $data = $this->node->text($step->path, 4 * 1024 * 1024) ?? throw new Trouble('missing', ['name' => 'level.dat']);
        isset($step->data['was']) || $step->note(['was' => array_map(fn (string $name): ?int => Level::experiments($data)[$name] ?? null, array_combine($names = array_keys($step->data['set']), $names))]);
        $this->node->write($step->path, Level::with($data, $step->data['set']));

        return true;
    }

    private function levelBack(Step $step): void
    {
        $data = isset($step->data['was']) ? $this->node->text($step->path, 4 * 1024 * 1024) : null;
        if ($data !== null) {
            $this->node->write($step->path, Level::with($data, $step->data['was']));
        }
    }
}
