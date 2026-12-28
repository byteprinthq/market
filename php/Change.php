<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One thing Market did or is doing to a server.
 *
 * reading, review: a pack is being read, and waits for a yes. waiting, running: under way. done, failed. undoing, undone.
 *
 * @property int $id
 * @property string $uuid
 * @property string $kind install, update, remove, switch, pack, unpack, crossplay, uncross, addons, addon_set or addon_remove
 * @property string $status
 * @property array<string, mixed> $about
 * @property array{why: string, values: array<string, mixed>}|null $trouble
 * @property int $tries
 * @property bool $kept the old files are still there, so it can be taken back
 * @property Server $server
 */
final class Change extends Model
{
    public const array BUSY = ['reading', 'waiting', 'running', 'undoing'];

    /** Changes whose job got lost, as after a restart of the panel. One question on the index of status and time. */
    public static function stalled(): Builder
    {
        return self::query()->where(fn (Builder $query) => $query->whereIn('status', self::BUSY)->where('updated_at', '<', now()->subSeconds(150)))
            ->orWhere(fn (Builder $query) => $query->where('status', 'review')->whereJsonDoesntContainKey('about->review->contents'));
    }

    /** Asked by the scheduler every minute, so that nothing is started while there is nothing to do. False while the table is missing. */
    public static function waits(): bool
    {
        Place::mend();
        try {
            return self::stalled()->exists();
        } catch (\Illuminate\Database\QueryException) {
            return false;
        }
    }

    /** A pack that Market 1.0 has read: its summary lacks what the page shows now, so the pack is read once more. */
    public function outdated(): bool
    {
        return $this->status === 'review' && ! isset($this->about['review']['contents']);
    }

    protected $table = 'market_changes';

    protected $guarded = [];

    protected $casts = ['about' => 'array', 'trouble' => 'array', 'kept' => 'boolean', 'tries' => 'integer', 'user_id' => 'integer', 'server_id' => 'integer'];

    /** @var array<string, list<string>> */
    private static array $seen = [];

    /** @return HasMany<Step, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(Step::class)->orderBy('place');
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * One change at a time for a server: the next one would be planned with files that are just moving.
     *
     * @param  array<string, mixed>  $about
     * @param  list<array{act: string, path: string, data: array<string, mixed>}>|\Closure(self): list<array{act: string, path: string, data: array<string, mixed>}>  $steps
     */
    public static function begin(Server $server, ?User $user, string $kind, array $about, array|\Closure $steps, string $status = 'waiting'): self
    {
        $change = self::alone($server->id, function () use ($server, $user, $kind, $about, $steps, $status): self {
            self::free($server);
            $change = self::query()->create(['uuid' => (string) Str::uuid(), 'server_id' => $server->id, 'user_id' => $user?->id, 'kind' => $kind, 'status' => $status, 'about' => $about]);
            $change->plan($steps instanceof \Closure ? $steps($change) : $steps);

            return $change;
        });
        ChangeJob::dispatch($change->id);

        return $change;
    }

    /** Into its next state, only from one of these and only while nothing else is under way. Under the lock of begin(): of two clicks the first one counts. @param list<string> $from */
    public function turn(string $status, array $from): void
    {
        self::alone($this->server_id, function () use ($status, $from): void {
            self::free($this->server, $this->id);
            if (self::query()->whereKey($this->id)->whereIn('status', $from)->update(['status' => $status, 'tries' => 0, 'updated_at' => now()]) !== 1) {
                throw new Trouble('changed', status: 409);
            }
        });
        $this->refresh();
        ChangeJob::dispatch($this->id);
    }

    /** Whoever waits longer than a moment for the others hears that somebody is at work. */
    private static function alone(int $server, \Closure $do): mixed
    {
        try {
            return Cache::lock("market:begin:$server", 20)->block(5, $do);
        } catch (LockTimeoutException) {
            throw new Trouble('working', status: 409);
        }
    }

    public static function free(Server $server, ?int $but = null): void
    {
        if (self::query()->where('server_id', $server->id)->whereIn('status', self::BUSY)->whereKeyNot($but ?? 0)->exists()) {
            throw new Trouble('working', status: 409);
        }
    }

    /** @param list<array{act: string, path: string, data: array<string, mixed>}> $steps */
    public function plan(array $steps): void
    {
        $rows = [];
        foreach ($steps as $place => $step) {
            $rows[] = ['change_id' => $this->id, 'place' => $place, 'act' => $step['act'], 'path' => $step['path'], 'data' => json_encode($step['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
        }
        DB::transaction(function () use ($rows): void {
            foreach (array_chunk($rows, 300) as $some) {
                Step::query()->insert($some);
            }
        });
    }

    /** A person may stop it while it goes forward. The worker looks between two steps, so no file is left half moved. */
    public function stoppable(): bool
    {
        return in_array($this->status, ['reading', 'waiting', 'running'], true) && ! $this->halting();
    }

    public function halt(User $user): void
    {
        Cache::put("market:halt:$this->id", $user->id, 7200);
    }

    public function halting(): bool
    {
        return Cache::has("market:halt:$this->id");
    }

    /** The one who stopped it, told once. */
    public function halted(): ?int
    {
        $by = Cache::pull("market:halt:$this->id");

        return $by === null ? null : (int) $by;
    }

    /** Does it need the server to be off, and Versions to wait? */
    public function whole(): bool
    {
        return in_array($this->kind, ['pack', 'unpack', 'crossplay', 'uncross'], true) || ($this->about['whole'] ?? false);
    }

    /** The folder on the server for what this change has put aside and what is on its way. */
    public function home(string $inside = ''): string
    {
        return Node::HOME.'/'.$this->uuid.($inside === '' ? '' : "/$inside");
    }

    /** What a person has sent for this change, on the server. */
    public function dropSent(): void
    {
        if ($this->kind === 'addons') {
            rescue(fn () => (new Node($this->server))->delete($this->home('in')), report: false);
        }
    }

    /** The pack this change is made of, kept in the panel until it is finished. */
    public function pack(): string
    {
        return Place::folder('packs')."/{$this->uuid}.zip";
    }

    /** The pack its makers offer for servers, beside the one for players (CurseForge). */
    public function side(): string
    {
        return $this->pack().'.server';
    }

    /** Can it be taken back now? Not when a newer change has touched the same files: that one has to go first. */
    public function undoable(): bool
    {
        if (! $this->kept || ! in_array($this->status, ['done', 'failed'], true)) {
            return false;
        }

        return $this->follower() === null;
    }

    /** Why something that is finished cannot be taken back. @return array{why: string, name: string}|null */
    public function stuck(): ?array
    {
        return match (true) {
            ! in_array($this->status, ['done', 'failed'], true) => null,
            ! $this->kept => ['why' => 'old', 'name' => ''],
            ($later = $this->follower()) !== null => ['why' => 'later', 'name' => (string) ($later->about['title'] ?? '')],
            default => null,
        };
    }

    public function follower(): ?self
    {
        $newer = self::query()->where('server_id', $this->server_id)->where('id', '>', $this->id)->whereIn('status', ['done', 'failed', 'waiting', 'running', 'undoing'])->orderBy('id')->get();
        if ($newer->isEmpty()) {
            return null;
        }
        $mine = array_fill_keys($this->touched(), true);

        return $newer->first(fn (self $change): bool => array_any($change->touched(), fn (string $path): bool => isset($mine[$path])));
    }

    /** @return list<string> */
    private function touched(): array
    {
        // The list of changes asks for the same ones again and again.
        return self::$seen["{$this->id} {$this->status} {$this->updated_at}"] ??= $this->steps()->where('done', true)->get()->flatMap(fn (Step $step): array => $step->path === '' ? [] : [$step->path, ...($step->data['old'] ?? []), ...(isset($step->data['to']) ? [$step->data['to']] : [])])->all();
    }

    /** @return array<string, mixed> */
    public function toShow(): array
    {
        $count = in_array($this->status, ['done', 'undone', 'review', 'reading'], true) ? [1, 1] : [(int) $this->steps()->where('done', true)->count(), (int) $this->steps()->count()];
        $undoing = in_array($this->status, ['undoing', 'undone'], true);
        $stuck = $this->stuck();
        $status = $this->outdated() ? 'reading' : $this->status;
        $about = array_diff_key($this->about, ['agreed' => 1, 'pack' => 1, 'side' => 1, 'steps' => 1, 'back_by' => 1, 'picture' => 1, 'many' => 1, 'moving' => 1, 'single' => 1, 'sent' => 1, 'whole' => 1, 'guard' => 1, 'players' => 1]);
        if (isset($about['review']) && $status !== 'review') {
            // The lists of names are for the summary only; the history would be heavy with them.
            $about['review'] = array_intersect_key($about['review'], ['byhand' => 1]);
        }
        $now = in_array($this->status, self::BUSY, true) && $this->whole() ? $this->steps()->reorder('place', $undoing ? 'desc' : 'asc')->where('done', $undoing)->value('act') : null;

        return [
            'id' => $this->uuid, 'kind' => $this->kind, 'status' => $status, 'about' => $about, 'step' => $now, 'cancel' => $this->stoppable(), 'whole' => $this->whole(), 'trouble' => $this->trouble,
            'done' => $undoing ? max(0, ($this->about['steps'] ?? $count[1]) - $count[0]) : $count[0], 'total' => $undoing ? ($this->about['steps'] ?? $count[1]) : $count[1],
            'undo' => $stuck === null && in_array($this->status, ['done', 'failed'], true), 'stuck' => $stuck, 'person' => $this->user?->username, 'at' => $this->created_at?->toIso8601String(), 'ended' => in_array($this->status, self::BUSY, true) ? null : $this->updated_at?->toIso8601String(),
        ];
    }
}
