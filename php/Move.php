<?php

declare(strict_types=1);

namespace Market;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Versions\Versions;

/** What a pack asks of the server itself: other software, more memory, space, a start. Looks only; the Worker carries it out. */
final readonly class Move
{
    public const string BY = 'market';

    public function __construct(private Server $server, private User $user, private Setup $setup, private Node $node) {}

    /**
     * The software a pack needs, or null when what is there will do.
     *
     * @return array{software: string, version: string, build: ?string}|null
     */
    public function wants(?string $loader, ?string $game, ?string $build): ?array
    {
        $software = $loader ?? $this->setup->software;
        if ($software === null || $game === null) {
            return null;
        }
        $same = $software === $this->setup->software || ($loader === 'fabric' && $this->setup->software === 'quilt');
        if ($same && $game === $this->setup->game && ! $this->isOlder($software, $game, $build)) {
            return null;
        }

        return ['software' => $software, 'version' => $game, 'build' => ($build ?? '') === '' ? null : $build];
    }

    /** Is the loader that runs here older than the one the pack was made with? Not known counts as no. */
    private function isOlder(string $software, string $game, ?string $build): bool
    {
        if (($build ?? '') === '' || $software !== $this->setup->software || Versioned::there() !== 'yes') {
            return false;
        }
        $now = rescue(fn (): ?array => app(\Versions\Running::class)->known($this->server), null, false);
        $has = preg_replace('/^'.preg_quote($game, '/').'-/', '', (string) ($now['build'] ?? ''));

        return ($now['software'] ?? null) === $software && $has !== '' && version_compare($has, $build) < 0;
    }

    /**
     * @param  array<string, mixed>  $review  what the pack said (Pack::review)
     * @param  'along'|'fresh'|null  $world
     * @return array<string, mixed>
     */
    public function plan(array $review, ?string $world): array
    {
        $state = $this->node->status();
        $want = $this->wants($review['loader'], $review['game'], $review['loader_version']);
        $found = [
            'change' => $want !== null, 'from' => trim($this->setup->about()['label'].' '.$this->setup->game), 'to' => null, 'java' => null, 'egg' => null, 'how' => null,
            'world' => null, 'wish' => null, 'older' => false, 'held' => null, 'apart' => [], 'copy' => null,
            'folders' => [], 'running' => $state['state'] !== 'offline', 'eula' => ! $this->eula(),
            'memory' => ['has' => (int) $this->server->memory, 'wants' => self::memory((int) ($review['mods'] ?? 0))],
            'stops' => [], 'rights' => [], 'no_backup' => self::noBackup($this->server),
        ];
        $found['memory']['tight'] = $found['memory']['has'] > 0 && $found['memory']['has'] < $found['memory']['wants'];
        $rights = $found['running'] ? ['control.stop' => 'control_stop'] : [];
        $need = (int) $review['size'];
        if ($want !== null) {
            $found['to'] = ['name' => Setup::SOFTWARE[$want['software']]['label'], 'version' => $want['version'], 'build' => $want['build']];
            $found['folders'] = $this->folders($want['software']);
            $there = Versioned::there();
            $missing = $there === 'yes' ? Versions::eggMissing($this->server, $want['software']) : null;
            if ($there !== 'yes' || $missing !== null) {
                $found['how'] = $there !== 'yes' ? "versions_$there" : "egg_$missing";
            } else {
                // Only a newer loader for the same game: the world needs no copy.
                $usual = $want['software'] === $this->setup->software && $want['version'] === $this->setup->game ? 'as_is' : 'along';
                $world = $world === 'fresh' ? 'fresh' : $usual;
                $said = Versions::plan($this->server, $this->user, $want + ['world' => $world], self::BY);
                // An old world is never opened by an older game: only a new one is on offer then.
                if ($found['older'] = ($said['worlds'] ?? '') === 'older') {
                    $said = Versions::plan($this->server, $this->user, $want + ['world' => $world = 'fresh'], self::BY);
                }
                $found = ['to' => $said['to'] ?? $found['to'], 'java' => $said['java'] ?? null, 'egg' => ($said['egg']['move'] ?? false) ? $said['egg']['name'] : null,
                    'world' => ($said['world'] ?? null) === null ? null : $world, 'wish' => $world, 'held' => $said['held'] ?? null, 'apart' => $said['apart'] ?? [], 'copy' => $said['space']['size'] ?? null,
                    'stops' => array_values(array_filter($said['stops'], fn (array $stop): bool => $stop['code'] !== 'space')), 'rights' => array_column($said['rights'], 'text')] + $found;
                $need += (int) ($said['space']['need'] ?? 0) + (int) ($said['size'] ?? 0);
            }
        }
        foreach ($rights as $right => $word) {
            if (! $this->user->can($right, $this->server)) {
                $found['rights'][] = (string) __("ext-market::ui.rights.$word", [], $this->user->language);
            }
        }
        $free = $this->server->disk > 0 ? max(0, $this->server->disk * 1024 * 1024 - $state['disk']) : null;
        $found['space'] = ['need' => $need, 'free' => $free];
        if ($free !== null && $need > $free) {
            $found['stops'][] = ['code' => 'space', 'text' => (string) __('ext-market::ui.trouble.space', [], $this->user->language)];
        }

        return $found;
    }

    /** Why no backup can be made now. Better said in the summary than after the server was stopped. @return 'off'|'full'|'soon'|null */
    public static function noBackup(Server $server): ?string
    {
        $period = (int) config('backups.throttles.period');

        return match (true) {
            ! $server->backup_limit => 'off',
            $server->backups()->nonFailed()->count() >= $server->backup_limit => 'full',
            // The panel allows only a few within some minutes, deleted ones included.
            $period > 0 && $server->backups()->withTrashed()->nonFailed()->where('created_at', '>=', now()->subSeconds($period))->count() >= (int) config('backups.throttles.limit') => 'soon',
            default => null,
        };
    }

    /** An estimate: 2 GB for the game and 20 MB for each mod, in steps of half a gigabyte. Nobody writes down what a pack needs on a server. */
    public static function memory(int $mods): int
    {
        return min(12288, 2048 + (int) (ceil($mods * 20 / 512) * 512));
    }

    /** The folders with what only the old software loads. @return list<string> */
    private function folders(string $to): array
    {
        if ($to === $this->setup->software) {
            return [];
        }

        return array_values(array_filter(['plugins', 'mods'], fn (string $folder): bool => $this->node->folder($folder) !== []));
    }

    /** Everything a pack may have brought besides the world, for a start from nothing. It is put aside, never deleted. @return list<string> */
    public function settings(): array
    {
        return array_values(array_filter(['mods', 'config', 'defaultconfigs', 'kubejs', 'scripts', 'global_packs'], fn (string $folder): bool => $this->node->folder($folder) !== []));
    }

    public function eula(): bool
    {
        return preg_match('/^\s*eula\s*=\s*true\s*$/mi', $this->node->text('eula.txt') ?? '') === 1;
    }
}
