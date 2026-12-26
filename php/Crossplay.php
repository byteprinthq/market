<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Crossplay on one server: Geyser lets people of the Bedrock Edition in, Floodgate spares them an account of the Java Edition.
 *
 * @property int $server_id
 * @property array{platform: string, port: array{id: int, number: int, own: bool}, files: array<string, array{path: string, version: string, build: int|null, size: int, sha1: string|null}>, folders: list<string>, config: array{path: string, was: array<string, string|null>, now: array<string, mixed>}, check: array<string, mixed>|null} $about
 */
final class Crossplay extends Model
{
    protected $table = 'market_crossplay';

    protected $guarded = [];

    protected $casts = ['about' => 'array', 'server_id' => 'integer'];

    /** The folder of ViaVersion, which goes with it when crossplay brought it. */
    private const string VIA = 'plugins/ViaVersion';

    public static function of(Server $server): ?self
    {
        return self::query()->where('server_id', $server->id)->first();
    }

    /**
     * Why it cannot be here, or everything that would be put there. Asks the sources, but changes nothing.
     *
     * @return array{platform: ?string, stop: array{why: string, values: array<string, string>}|null, files: list<array<string, mixed>>, remarks: list<string>, java: ?string}
     */
    public static function plan(Server $server, Setup $setup, Node $node): array
    {
        $platform = Geyser::platform($setup->software);
        $said = ['platform' => $platform, 'files' => [], 'remarks' => [], 'java' => null];
        $stop = fn (string $why, array $values = []): array => ['stop' => ['why' => $why, 'values' => $values]] + $said;
        if ($platform === null) {
            return $stop('software', ['name' => $setup->about()['label']]);
        }
        $at = Geyser::PLATFORMS[$platform];
        if (preg_match('/java[_:-]?(\d{1,2})(?!\d)/i', (string) $server->image, $java) && (int) $java[1] < Geyser::JAVA) {
            return $stop('java', ['has' => $java[1], 'needs' => (string) Geyser::JAVA]);
        }
        $proxy = in_array($platform, ['velocity', 'bungeecord'], true);
        if (! $proxy && $setup->game === null) {
            return $stop('game_unknown');
        }
        if ($platform === 'spigot' && version_compare($setup->game, Geyser::OLDEST, '<')) {
            return $stop('game_old', ['game' => $setup->game, 'needs' => Geyser::OLDEST]);
        }
        if (! $proxy && self::behind($node)) {
            return $stop('proxy');
        }
        $games = Geyser::games($at['loader']);
        $said['java'] = $games[0] ?? null;
        if (in_array($platform, ['fabric', 'neoforge'], true) && ! in_array($setup->game, $games, true)) {
            return $games === [] ? $stop('source') : $stop('game', ['game' => $setup->game, 'needs' => implode(', ', $games)]);
        }

        $there = self::there($node, $at['folder']);
        $newest = Geyser::newest('geyser', $platform);
        $said['files'][] = ['role' => 'geyser', 'title' => 'Geyser', 'path' => "{$at['folder']}/{$at['jar']}", 'old' => $there['geyser'], 'size' => 0] + $newest;
        [$download, $jar] = $at['floodgate'];
        if ($download !== null) {
            $said['files'][] = ['role' => 'floodgate', 'title' => 'Floodgate', 'path' => "{$at['folder']}/$jar", 'old' => $there['floodgate'], 'size' => 0] + Geyser::newest('floodgate', $download);
        } elseif (($found = Geyser::beside('floodgate', $at['loader'], $setup->game)) !== null) {
            $said['files'][] = ['role' => 'floodgate', 'title' => 'Floodgate', 'path' => "{$at['folder']}/$jar", 'old' => $there['floodgate']] + self::from($found);
        } else {
            return $stop('game', ['game' => $setup->game, 'needs' => implode(', ', $games)]);
        }
        if ($platform === 'fabric' && $there['fabric-api'] === []) {
            $found = Geyser::beside('fabric-api', 'fabric', $setup->game) ?? throw new Trouble('gone', ['name' => 'Fabric API']);
            $said['files'][] = ['role' => 'fabric-api', 'title' => 'Fabric API', 'path' => "{$at['folder']}/".Names::file($found['file']['name']), 'old' => []] + self::from($found);
        }
        if ($platform === 'spigot') {
            // Geyser speaks as the newest game of the Java Edition. An older server needs somebody who translates.
            if ($said['java'] === null) {
                $said['remarks'][] = 'via_unknown';
            } elseif ($there['via'] === [] && version_compare($setup->game, $said['java'], '<')) {
                $found = Geyser::beside('viaversion', $setup->software === 'folia' ? 'folia' : 'paper', $said['java']) ?? throw new Trouble('gone', ['name' => 'ViaVersion']);
                $said['files'][] = ['role' => 'via', 'title' => 'ViaVersion', 'path' => "{$at['folder']}/".Names::file($found['file']['name']), 'old' => []] + self::from($found);
            }
        } elseif ($proxy) {
            $said['remarks'][] = 'via_behind';
        }

        return ['stop' => null] + $said;
    }

    /** @param array<string, mixed> $found @return array<string, mixed> */
    private static function from(array $found): array
    {
        preg_match('/^(.*?)-b(\d+)$/', $found['number'], $part);

        return ['version' => $part[1] ?? $found['number'], 'build' => isset($part[2]) ? (int) $part[2] : null, 'url' => $found['file']['url'], 'sums' => $found['file']['sums'], 'size' => $found['file']['size'], 'date' => $found['date']];
    }

    /** Which of them lie in the folder already, whoever put them there. @return array<string, list<string>> */
    public static function there(Node $node, string $folder): array
    {
        $found = ['geyser' => [], 'floodgate' => [], 'via' => [], 'fabric-api' => []];
        foreach ($node->folder($folder) as $name => $one) {
            $name = (string) $name;
            $role = match (true) {
                $one['folder'] => null,
                preg_match(Geyser::NAMED, $name) === 1 => str_starts_with(strtolower($name), 'g') ? 'geyser' : 'floodgate',
                preg_match('/^viaversion(?![a-z]).*\.jar$/i', $name) === 1 => 'via',
                preg_match('/^fabric-api(?!-base).*\.jar$/i', $name) === 1 => 'fabric-api',
                default => null,
            };
            $role === null || $found[$role][] = "$folder/$name";
        }

        return $found;
    }

    /** A server that only takes people from a proxy: Bedrock players have to come in there. */
    private static function behind(Node $node): bool
    {
        $paper = $node->text('config/paper-global.yml');
        if ($paper !== null && Nested::value($paper, 'proxies.velocity.enabled') === true) {
            return true;
        }
        $spigot = $node->text('spigot.yml');

        return $spigot !== null && Nested::value($spigot, 'settings.bungeecord') === true;
    }

    /** What is there now, compared with what was put there. @return array<string, mixed>|null */
    public function state(Server $server, Node $node, ?array $plan): ?array
    {
        $port = Allocation::query()->where('server_id', $server->id)->find($this->about['port']['id']);
        $newest = array_column($plan['files'] ?? [], null, 'role');
        $files = [];
        foreach ($this->about['files'] as $role => $file) {
            $now = $node->stat($file['path']);
            $known = $now === null ? null : Known::at($server->id, $file['path']);
            $own = $now !== null && $now['size'] === $file['size'];
            // Updated under Installed: the source has given it a number there.
            preg_match('/^(\d[\d.]*)-b(\d+)$/', ! $own && $known?->size === $now['size'] ? (string) ($known->origin['number'] ?? '') : '', $part);
            $build = $own ? $file['build'] : (isset($part[2]) ? (int) $part[2] : null);
            $files[] = ['role' => $role, 'name' => basename($file['path']), 'here' => $now !== null, 'version' => $own ? $file['version'] : ($part[1] ?? null), 'build' => $build,
                'newer' => in_array($role, ['geyser', 'floodgate'], true) && isset($newest[$role]) && ($now === null || $build === null || $build < $newest[$role]['build']) ? $newest[$role]['version'].' b'.$newest[$role]['build'] : null];
        }

        return ['port' => $port?->port, 'host' => $port === null ? null : Port::host($port), 'files' => $files, 'check' => $this->about['check'] ?? null, 'since' => $this->created_at?->toIso8601String()];
    }

    /**
     * @param  array{files: list<array<string, mixed>>, platform: string}  $plan
     * @param  array{port: int|null, start: bool, running: bool}  $agreed  port null: a new one
     * @return list<array{act: string, path: string, data: array<string, mixed>}>
     */
    public static function steps(Server $server, Node $node, array $plan, array $agreed): array
    {
        $at = Geyser::PLATFORMS[$plan['platform']];
        $row = self::of($server);
        $port = $agreed['port'];
        $steps = $agreed['running'] && $agreed['start'] ? [self::step('stop')] : [];
        $samePort = $row !== null && $port === $row->about['port']['id'];
        $steps[] = self::step('port', data: ['id' => $port, 'own' => $samePort && $row->about['port']['own']]);
        $brings = array_any($plan['files'], fn (array $file): bool => $file['role'] === 'via');
        foreach ([$at['home'], $at['floodgate'][2], ...($brings ? [self::VIA] : [])] as $folder) {
            $steps[] = self::step('home', $folder);
        }
        $files = $row->about['files'] ?? [];
        foreach ($plan['files'] as $file) {
            if ($row !== null && self::same($node, $files[$file['role']] ?? null, $file)) {
                continue;
            }
            $steps[] = self::step('put', $file['path'], ['url' => $file['url'], 'sums' => $file['sums'], 'size' => $file['size'], 'title' => $file['title'], 'free' => true, 'old' => array_values(array_unique([...$file['old'], ...($node->stat($file['path']) === null ? [] : [$file['path']])]))]);
            $files[$file['role']] = ['path' => $file['path'], 'version' => $file['version'], 'build' => $file['build']];
        }
        $config = "{$at['home']}/config.yml";
        $text = $node->text($config) ?? '';
        $set = ['bedrock.port' => 0, 'bedrock.clone-remote-port' => false, 'bedrock.signaling.advertise-addresses' => []];
        // Older settings call the way to the Java side "remote"; Geyser carries them over by itself at its next start.
        $set[Nested::value($text, 'java') === null && Nested::value($text, 'remote') !== null ? 'remote.auth-type' : 'java.auth-type'] = 'floodgate';
        if (! in_array(Nested::value($text, 'bedrock.transport'), ['nethernet', 'both'], true)) {
            $set['bedrock.transport'] = 'nethernet';
        }
        $number = $port === null ? null : Allocation::query()->whereKey($port)->value('port');
        $steps[] = self::step('yaml', $config, ['set' => $set, 'other' => Nested::value($text, 'bedrock.port') !== $number || (Nested::value($text, 'java.auth-type') ?? Nested::value($text, 'remote.auth-type')) !== 'floodgate']);
        $steps[] = self::step('cross', data: ['about' => ['platform' => $plan['platform'], 'files' => $files]]);
        if ($row !== null && ! $samePort && $row->about['port']['own']) {
            $steps[] = self::step('port', data: ['off' => true, 'id' => $row->about['port']['id']]);
        }
        if ($agreed['start']) {
            array_push($steps, self::step('start'), self::step('ask'));
        }

        return $steps;
    }

    /** Is there anything an update would bring, or is this the same port and the same files? @param list<array<string, mixed>> $steps */
    public static function brings(array $steps, ?self $row, ?int $port): bool
    {
        return $row === null || $row->about['port']['id'] !== $port || array_any($steps, fn (array $step): bool => $step['act'] === 'put' || ($step['data']['other'] ?? false));
    }

    /** @param array<string, mixed>|null $was @param array<string, mixed> $file */
    private static function same(Node $node, ?array $was, array $file): bool
    {
        return $was !== null && $was['path'] === $file['path'] && $was['version'] === $file['version'] && $was['build'] === $file['build'] && ($node->stat($was['path'])['size'] ?? null) === ($was['size'] ?? 0);
    }

    /**
     * Everything it brought goes, and only that.
     *
     * @param  list<string>  $keep  roles of files others may need: via, fabric-api
     * @return list<array{act: string, path: string, data: array<string, mixed>}>
     */
    public function stepsOff(Node $node, array $keep, bool $running, bool $start): array
    {
        $steps = $running ? [self::step('stop')] : [];
        foreach ($this->about['files'] as $role => $file) {
            if (! in_array($role, $keep, true) && $node->stat($file['path']) !== null) {
                $steps[] = self::step('aside', $file['path']);
            }
        }
        foreach ($this->about['folders'] as $folder) {
            if (! ($folder === self::VIA && in_array('via', $keep, true)) && $node->stat($folder) !== null) {
                $steps[] = self::step('aside', $folder);
            }
        }
        // Settings that were there before: only our lines go back.
        $config = $this->about['config'];
        if (! in_array(Node::parent($config['path']), $this->about['folders'], true) && $config['was'] !== [] && $node->stat($config['path']) !== null) {
            $steps[] = self::step('yaml', $config['path'], ['back' => $config['was'], 'ours' => $config['now'] ?? []]);
        }
        $steps[] = self::step('cross', data: ['off' => true]);
        if ($this->about['port']['own']) {
            $steps[] = self::step('port', data: ['off' => true, 'id' => $this->about['port']['id']]);
        }
        if ($start) {
            $steps[] = self::step('start');
        }

        return $steps;
    }

    /** @param array<string, mixed> $data @return array{act: string, path: string, data: array<string, mixed>} */
    private static function step(string $act, string $path = '', array $data = []): array
    {
        return ['act' => $act, 'path' => $path, 'data' => $data];
    }

    /** Asks the port and remembers the answer. @return array{ok: bool, at: string, version?: string, name?: string} */
    public function check(Server $server): array
    {
        $port = Allocation::query()->where('server_id', $server->id)->find($this->about['port']['id']);
        $said = $port === null ? null : Bedrock::ask($server, $port);
        $check = ['ok' => $said !== null, 'at' => now()->toIso8601String()] + ($said ?? []);
        // The answer took seconds, and a change may have written the row anew in them: only the answer goes in, and only for the port that was asked.
        DB::transaction(function () use ($check): void {
            $now = self::query()->whereKey($this->id)->lockForUpdate()->first();
            $now === null || $now->about['port']['id'] !== $this->about['port']['id'] || $now->update(['about' => ['check' => $check] + $now->about]);
        });

        return $check;
    }
}
