<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * Folders that packs and changes of the software have put aside whole: plugins_before_7, world_before_3, mods_pack_2. Nothing takes them away by
 * itself, because a world in them may be the only one of its kind. So their size is shown, and a person can delete them.
 */
final readonly class Kept
{
    /** Listings asked and seconds spent for the sizes of one answer. What is not counted by then is said to be unknown, and counted on the next look. */
    private const int LOOKS = 1500;

    private const int SECONDS = 12;

    public function __construct(private Server $server, private Node $node, private string $world) {}

    /** @return list<array{name: string, why: string, size: ?int, at: string, needed: bool}> needed: a way back that is still open leads through it */
    public function all(): array
    {
        [$looks, $until] = [self::LOOKS, microtime(true) + self::SECONDS];
        $needed = $this->needed();
        $all = [];
        foreach ($this->node->folder('') as $name => $one) {
            $name = (string) $name;
            if ($one['folder'] && ($why = $this->why($name)) !== null) {
                $all[] = ['name' => $name, 'why' => $why, 'size' => $this->size($name, $one['modified'], $looks, $until), 'at' => $one['modified'], 'needed' => in_array($name, $needed, true)];
            }
        }
        usort($all, fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return $all;
    }

    public function delete(string $name): void
    {
        $there = $this->node->stat($name);
        if ($this->why($name) === null || $there === null || ! $there['folder']) {
            throw new Trouble('missing', ['name' => $name], 404);
        }
        // The one lock every change takes: none may begin while this looks.
        Cache::lock("market:begin:{$this->server->id}", 60)->block(5, function () use ($name): void {
            Change::free($this->server);
            if (Versioned::there() === 'yes' && \Versions\Change::runningOn($this->server) !== null) {
                throw new Trouble('working', status: 409);
            }
            $this->node->delete($name);
        });
    }

    /** Is the name one that Market or Versions gives? Anything else is none of our business, however it is called. @return 'before'|'after'|'pack'|null */
    private function why(string $name): ?string
    {
        if (preg_match('/^(.+)_(before|after|pack)_\d{1,12}$/D', $name, $found) !== 1) {
            return null;
        }
        $worlds = [$this->world, "{$this->world}_nether", "{$this->world}_the_end"];

        return in_array($found[1], ['plugins', 'mods', 'config', 'defaultconfigs', 'kubejs', 'scripts', 'global_packs', ...($found[2] === 'pack' ? [] : $worlds)], true) ? $found[2] : null;
    }

    /** @return list<string> */
    private function needed(): array
    {
        $names = array_column(Packed::current($this->server)?->about['folders'] ?? [], 1);
        foreach (Change::query()->where('server_id', $this->server->id)->where('kept', true)->whereIn('status', ['done', 'failed'])->whereIn('kind', ['pack', 'unpack', 'install'])->get() as $change) {
            if ($change->undoable()) {
                array_push($names, ...$change->steps()->where('act', 'rename')->where('done', true)->get()->map(fn (Step $step): string => (string) $step->data['to'])->all());
            }
        }
        $last = Versioned::there() === 'yes' ? \Versions\Change::undoable($this->server) : null;
        if ($last !== null) {
            foreach (['', '_nether', '_the_end'] as $part) {
                array_push($names, "{$this->world}{$part}_before_{$last->id}", "{$this->world}{$part}_after_{$last->id}");
            }
        }

        return $names;
    }

    /** Nothing writes into these folders, so what was counted once stays right for as long as the folder is the same. */
    private function size(string $name, string $modified, int &$looks, float $until): ?int
    {
        $key = "market:kept:{$this->server->id}:$name:$modified";
        $known = Cache::get($key);
        if (is_int($known)) {
            return $known;
        }
        [$todo, $bytes] = [[$name], 0];
        try {
            while ($todo !== []) {
                if (--$looks < 0 || microtime(true) > $until) {
                    return null;
                }
                $at = array_pop($todo);
                Listing::each($this->server, "/$at", function (array $one) use (&$todo, &$bytes, $at): void {
                    if ($one['symlink'] ?? false) {
                        return;
                    }
                    if ($one['directory'] ?? false) {
                        $todo[] = "$at/{$one['name']}";
                    } else {
                        $bytes += (int) ($one['size'] ?? 0);
                    }
                });
            }
        } catch (Throwable) {
            return null;
        }
        Cache::put($key, $bytes, 86400 * 7);

        return $bytes;
    }
}
