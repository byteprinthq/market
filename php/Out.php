<?php

declare(strict_types=1);

namespace Market;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Versions\Versions;

/** Taking a modpack off again: its files, and if wanted the software, the plugins and the world from before it. */
final readonly class Out
{
    public function __construct(private Server $server, private User $user, private Node $node) {}

    /** @return array<string, mixed> with the steps for what was chosen */
    public function plan(bool $software = true, bool $backup = false, bool $start = false): array
    {
        $pack = Packed::current($this->server) ?? throw new Trouble('missing', ['name' => 'Modpack'], 404);
        [$take, $mine] = $this->files($pack);
        $way = $this->way($pack);
        $running = $this->node->status()['state'] !== 'offline';
        $rights = $running && ! $this->user->can('control.stop', $this->server) ? [(string) __('ext-market::ui.rights.control_stop', [], $this->user->language)] : [];
        $steps = [['act' => 'stop', 'path' => '', 'data' => []]];
        if ($backup) {
            $steps[] = ['act' => 'backup', 'path' => '', 'data' => ['name' => "Before {$pack->about['title']}"]];
        }
        foreach ($take as $path) {
            $steps[] = ['act' => 'aside', 'path' => $path, 'data' => []];
        }
        if ($software && $way !== null && $way['how'] === null) {
            $rights = [...$rights, ...array_column($way['rights'], 'text')];
            $steps[] = ['act' => 'software', 'path' => '', 'data' => ['back' => $way['back'], 'want' => $way['want']]];
            foreach ($pack->about['folders'] ?? [] as [$folder, $kept]) {
                if ($this->node->stat($kept) === null) {
                    continue;
                }
                // Mods somebody added to the pack are for its loader: they stay beside, whole.
                if ($this->node->stat($folder) !== null) {
                    $steps[] = ['act' => 'rename', 'path' => $folder, 'data' => ['to' => $folder.'_pack_'.$pack->id, 'folder' => true]];
                }
                $steps[] = ['act' => 'rename', 'path' => $kept, 'data' => ['to' => $folder]];
            }
        }
        if ($start) {
            $steps[] = ['act' => 'start', 'path' => '', 'data' => []];
        }

        return [
            'id' => $pack->id, 'title' => $pack->about['title'], 'number' => $pack->about['number'], 'files' => count($take), 'mine' => array_slice($mine, 0, 200), 'running' => $running,
            'software' => $way === null ? null : array_diff_key($way, ['back' => 1, 'want' => 1]), 'rights' => $rights, 'steps' => $steps,
        ];
    }

    /** What the pack brought and nobody has touched goes, and every mod of it. Settings somebody has changed stay. @return array{list<string>, list<string>} */
    private function files(Packed $pack): array
    {
        $take = $mine = [];
        foreach ($pack->files as $path => $file) {
            $path = (string) $path;
            $there = $this->node->stat($path);
            $off = $file['put'] && $there === null ? $this->node->stat($path.Shelf::OFF) : null;
            if ($off !== null) {
                $take[] = $path.Shelf::OFF;
            } elseif ($there !== null && ($file['put'] || str_ends_with(strtolower($path), '.jar') || Packed::untouched($file, $there) === true)) {
                $take[] = $path;
            } elseif ($there !== null) {
                $mine[] = $path;
            }
        }

        return [$take, $mine];
    }

    /** The way to the software from before. Null: the pack did not change it. @return array<string, mixed>|null */
    private function way(Packed $pack): ?array
    {
        $before = $pack->about['before'] ?? null;
        if (! isset($before['software'], $before['version'])) {
            return null;
        }
        $name = trim(($before['name'] ?? '').' '.$before['version']);
        $there = Versioned::there();
        if ($there !== 'yes') {
            return ['name' => $name, 'how' => "versions_$there", 'stops' => [], 'rights' => [], 'world' => null, 'back' => null, 'want' => null];
        }
        $id = $pack->about['software'] ?? null;
        if ($id !== null && Versions::undoable($this->server, $id)) {
            $said = Versions::planBack($this->server, $this->user, $id, Move::BY);

            return ['name' => $name, 'how' => null, 'stops' => $said['stops'], 'rights' => $said['rights'], 'world' => $said['world'] ?? null, 'back' => $id, 'want' => null];
        }
        $want = ['software' => $before['software'], 'version' => $before['version'], 'build' => $before['build'] ?? null, 'world' => 'along'];
        $said = Versions::plan($this->server, $this->user, $want, Move::BY);
        if (($said['worlds'] ?? '') === 'older') {
            $said = Versions::plan($this->server, $this->user, ['world' => 'fresh'] + $want, Move::BY);
            $want['world'] = 'fresh';
        }

        return ['name' => $name, 'how' => null, 'stops' => $said['stops'], 'rights' => $said['rights'], 'world' => $want['world'], 'back' => null, 'want' => $want];
    }
}
