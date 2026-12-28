<?php

declare(strict_types=1);

namespace Market;

use Market\Sources\Modrinth;
use Market\Sources\Sources;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * What another extension may ask of Market before it changes the software of a server: which plugins, mods and data packs fit the new one, and
 * whether Market can bring them along. Plain values in and out; the rights of the person are checked here, each time. The names and the meaning of
 * what is here stay as they are; new keys may be added.
 */
final class Ahead
{
    /** Grows when something is added that a caller may want to rely on. */
    public const int CONTRACT = 1;

    /** So many projects are asked one by one: the sources that take a whole list at once are not among them. */
    private const int SINGLE = 40;

    /** Seconds after which the rest is unknown: somebody is waiting for the answer. */
    private const int SPAN = 20;

    /**
     * Every file and what it is for the new software. state:
     *
     * fits: its makers name this version. update: this one does not, but `newest` does. none: they name no version for it. lost: the new software does
     * not load this kind of thing at all. unknown: nobody can say, because it was not recognised, its source does not answer, or it names no versions.
     *
     * `newest` is the newest that fits, also for one that fits already. `off`: it is switched off now.
     *
     * @return array{files: list<array{path: string, name: string, kind: string, off: bool, state: 'fits'|'update'|'none'|'lost'|'unknown', number: string, newest: array{id: string, number: string}|null, link: ?string}>, may: bool}
     */
    public static function of(Server $server, User $user, string $software, ?string $version): array
    {
        abort_unless(Guard::allows($user, $server, 'view'), 403);
        $node = new Node($server);
        $now = Setup::of($server, $node);
        $files = self::look($server, $now, $node, $now->toward($software, $version));

        return ['files' => array_map(fn (array $one): array => array_diff_key($one, ['origin' => 1]), $files), 'may' => Guard::allows($user, $server, 'install') && Guard::allows($user, $server, 'manage')];
    }

    /**
     * The files that have to change with the software, worked out and kept by the caller until begin(). Asked before the change, because
     * afterwards nobody can ask a person any more. `names` says what will happen, `left` which newer versions could not be taken and why.
     *
     * @param  bool  $off  switch off what does not fit, instead of leaving it to the software to stumble over
     * @return array{title: string, names: list<string>, off: list<string>, left: list<array{name: string, why: string}>, steps: list<array{act: string, path: string, data: array<string, mixed>}>}
     */
    public static function prepare(Server $server, User $user, string $software, ?string $version, bool $bring, bool $off): array
    {
        abort_unless(Guard::allows($user, $server, 'install') && Guard::allows($user, $server, 'manage'), 403);
        $node = new Node($server);
        $now = Setup::of($server, $node);
        $setup = $now->toward($software, $version);
        $files = array_values(array_filter(self::look($server, $now, $node, $setup), fn (array $one): bool => ! $one['off']));
        $steps = $names = $left = $done = [];
        $folders = (new Shelf($server, $setup, $node))->folders();
        foreach ($bring ? $files : [] as $one) {
            // Data packs of another world belong to that world, and stay as they are.
            if ($one['state'] !== 'update' || ! in_array(Node::parent($one['path']), $folders, true)) {
                continue;
            }
            try {
                // Each one by itself: one that cannot come along does not keep the others back.
                $plan = (new Planner($server, $setup, $node, new Shelf($server, $now, $node)))->plan([['source' => $one['origin']['source'], 'project' => $one['origin']['project'], 'version' => $one['newest']['id'], 'type' => $one['kind']]]);
                $some = Planner::steps($plan, array_values(array_filter(array_column($plan['items'], 'there'))));
            } catch (Trouble $trouble) {
                $left[] = ['name' => $one['name'], 'why' => $trouble->words()];

                continue;
            }
            foreach ($plan['items'] as $item) {
                if ($item['does'] !== 'same' && ! isset($done[$item['path']])) {
                    $names[] = $item['title'].' '.$item['number'];
                }
            }
            foreach ($some as $step) {
                // Two of them may need the same library.
                isset($done[$step['path']]) || $steps[] = $step;
                $done[$step['path']] = true;
            }
        }
        $moved = array_merge(...array_map(fn (array $step): array => $step['data']['old'] ?? [], $steps));
        $silent = [];
        foreach ($off ? $files : [] as $one) {
            if ($one['state'] === 'none' && ! in_array($one['path'], $moved, true) && $node->stat($one['path'].Shelf::OFF) === null) {
                $steps[] = ['act' => 'rename', 'path' => $one['path'], 'data' => ['to' => $one['path'].Shelf::OFF]];
                $silent[] = $one['name'];
            }
        }

        return ['title' => implode(', ', array_slice([...$names, ...$silent], 0, 3)), 'names' => $names, 'off' => $silent, 'left' => $left, 'steps' => $steps];
    }

    /**
     * Does what was prepared, as a change of Market that stands in its history and can be taken back there. For somebody who holds the server
     * already: it is not asked whether Versions is at work.
     *
     * @param  array<string, mixed>  $prepared
     */
    public static function begin(Server $server, User $user, array $prepared, string $by): int
    {
        abort_unless(Guard::allows($user, $server, 'install') && Guard::allows($user, $server, 'manage'), 403);
        if ($prepared['steps'] === []) {
            throw new Trouble('same');
        }
        $change = Change::begin($server, $user, 'update', ['title' => $prepared['title'], 'names' => [...$prepared['names'], ...$prepared['off']], 'by' => $by], $prepared['steps']);
        Activity::event('market:update')->subject($server)->property(['names' => implode(', ', [...$prepared['names'], ...$prepared['off']])])->log();

        return $change->id;
    }

    /** @return array{status: 'running'|'done'|'failed'|'undone', percent: int, why: ?string} */
    public static function follow(Server $server, int $id): array
    {
        $change = self::find($server, $id);
        $all = max(1, $change->steps()->count());
        $trouble = $change->trouble === null ? null : (new Trouble($change->trouble['why'], (array) $change->trouble['values']))->words();

        return ['status' => match ($change->status) {
            'done', 'failed', 'undone' => $change->status, default => 'running'
        }, 'percent' => (int) (100 * $change->steps()->where('done', true)->count() / $all), 'why' => $trouble];
    }

    /** Can it still be taken back, and would that put back what it changed and nothing newer? */
    public static function undoable(Server $server, int $id): bool
    {
        return Change::query()->whereKey($id)->where('server_id', $server->id)->first()?->undoable() ?? false;
    }

    /** Takes it back. False: there is nothing to take back any more. */
    public static function undo(Server $server, int $id): bool
    {
        $change = self::find($server, $id);
        if (in_array($change->status, ['undoing', 'undone'], true)) {
            return true;
        }
        // One that failed on the way has kept what it moved so far.
        if ($change->status !== 'failed' && ! $change->undoable()) {
            return false;
        }
        $change->turn('undoing', ['done', 'failed']);

        return true;
    }

    private static function find(Server $server, int $id): Change
    {
        return Change::query()->whereKey($id)->where('server_id', $server->id)->first() ?? throw new Trouble('changed', status: 409);
    }

    /** @return list<array<string, mixed>> */
    private static function look(Server $server, Setup $now, Node $node, Setup $setup): array
    {
        $shelf = new Shelf($server, $now, $node);
        $files = $shelf->all();
        if (array_any($files, fn (array $one): bool => ! $one['read'])) {
            $shelf->identify();
            $files = $shelf->all();
        }
        $end = microtime(true) + self::SPAN;
        [$sums, $new] = [[], []];
        $asked = fn (array $one): bool => $one['origin'] !== null && Sources::on($one['origin']['source']) && in_array($one['origin']['source'], Limits::sources($server), true);
        $loads = fn (array $one): bool => $setup->can($one['type']);
        $list = array_filter($files, fn (array $one): bool => $asked($one) && $loads($one) && $one['origin']['source'] === 'modrinth' && $one['sha1'] !== null);
        $away = false;
        try {
            $sums = $list === [] ? [] : (new Modrinth)->known(array_values(array_unique(array_column($list, 'sha1'))));
            foreach (array_unique(array_column($list, 'type')) as $type) {
                $new += (new Modrinth)->newer(array_values(array_unique(array_column(array_filter($list, fn (array $one): bool => $one['type'] === $type), 'sha1'))), $setup, $type);
            }
        } catch (Trouble) {
            $away = true;
        }
        $left = self::SINGLE;
        $found = [];
        foreach ($files as $one) {
            [$state, $newest] = ['unknown', null];
            if (! $loads($one)) {
                $state = 'lost';
            } elseif ($asked($one) && $one['origin']['source'] === 'modrinth' && $one['sha1'] !== null) {
                if (! $away && isset($sums[$one['sha1']])) {
                    [$state, $newest] = self::weigh($sums[$one['sha1']], $new[$one['sha1']] ?? null, $setup, $one['type']);
                }
            } elseif ($asked($one) && $left-- > 0 && microtime(true) < $end) {
                try {
                    $from = Sources::get($one['origin']['source']);
                    $all = $from->versions($one['origin']['project'], $setup, $one['type'], false);
                    $here = array_find($all, fn (array $version): bool => $version['id'] === $one['origin']['version']);
                    $fits = array_values(array_filter($all, fn (array $version): bool => self::says($version, $setup, $one['type']) === 'yes' && $version['away'] === null));
                    [$state, $newest] = $here === null && $fits === [] ? ['unknown', null] : self::weigh($here, Shelf::best($fits), $setup, $one['type']);
                } catch (Trouble) {
                    // Its source does not answer: then nobody knows.
                }
            }
            $about = $one['origin'] ?? null;
            $found[] = [
                'path' => $one['path'], 'name' => ($about['title'] ?? '') ?: (($one['about']['name'] ?? '') ?: $one['name']), 'kind' => $one['type'], 'off' => $one['off'], 'state' => $state,
                'number' => (string) ($about['number'] ?? $one['about']['version'] ?? ''), 'newest' => $newest === null ? null : ['id' => $newest['id'], 'number' => $newest['number']],
                'link' => Page::link($about['link'] ?? null), 'origin' => $about,
            ];
        }
        $order = ['none' => 0, 'lost' => 1, 'unknown' => 2, 'update' => 3, 'fits' => 4];
        usort($found, fn (array $a, array $b): int => [$a['off'], $order[$a['state']], strtolower($a['name'])] <=> [$b['off'], $order[$b['state']], strtolower($b['name'])]);

        return $found;
    }

    /** @param array<string, mixed>|null $here @param array<string, mixed>|null $best @return array{string, array<string, mixed>|null} */
    private static function weigh(?array $here, ?array $best, Setup $setup, string $type): array
    {
        $says = $here === null ? 'unknown' : self::says($here, $setup, $type);

        return [match (true) {
            $says === 'yes' => 'fits',
            $best !== null && $best['id'] !== ($here['id'] ?? null) => 'update',
            $says === 'unknown' => 'unknown',
            default => 'none',
        }, $best];
    }

    /** As Setup::fits(), but "1.21" that means every 1.21 is no promise for one of them, and one that names no version makes none. */
    private static function says(array $version, Setup $setup, string $type): string
    {
        $said = $setup->fits($version, $type);
        if ($said !== 'yes' || $setup->about()['game'] === 'proxy') {
            return $said;
        }

        return in_array($setup->game, $version['games'], true) ? 'yes' : 'unknown';
    }
}
