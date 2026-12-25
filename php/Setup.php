<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/** What a server is: its software, its game version and where its files belong. Found in its files, or chosen by a person. */
final readonly class Setup
{
    private const array PLUGINS = ['plugin', 'datapack', 'resourcepack'];

    private const array MODS = ['mod', 'modpack', 'datapack', 'resourcepack'];

    /**
     * loaders: the names Modrinth has for what this software can load. platform: the name Hangar has. store: which list Spigot's or CurseForge's things come from.
     */
    public const array SOFTWARE = [
        'paper' => ['label' => 'Paper', 'game' => 'minecraft', 'types' => self::PLUGINS, 'folder' => 'plugins', 'loaders' => ['paper', 'spigot', 'bukkit'], 'platform' => 'PAPER', 'store' => 'spigot'],
        'purpur' => ['label' => 'Purpur', 'game' => 'minecraft', 'types' => self::PLUGINS, 'folder' => 'plugins', 'loaders' => ['purpur', 'paper', 'spigot', 'bukkit'], 'platform' => 'PAPER', 'store' => 'spigot'],
        'folia' => ['label' => 'Folia', 'game' => 'minecraft', 'types' => self::PLUGINS, 'folder' => 'plugins', 'loaders' => ['folia']],
        'spigot' => ['label' => 'Spigot', 'game' => 'minecraft', 'types' => self::PLUGINS, 'folder' => 'plugins', 'loaders' => ['spigot', 'bukkit'], 'store' => 'spigot'],
        'bukkit' => ['label' => 'CraftBukkit', 'game' => 'minecraft', 'types' => self::PLUGINS, 'folder' => 'plugins', 'loaders' => ['bukkit'], 'store' => 'spigot'],
        'velocity' => ['label' => 'Velocity', 'game' => 'proxy', 'types' => ['plugin'], 'folder' => 'plugins', 'loaders' => ['velocity'], 'platform' => 'VELOCITY'],
        'waterfall' => ['label' => 'Waterfall', 'game' => 'proxy', 'types' => ['plugin'], 'folder' => 'plugins', 'loaders' => ['waterfall', 'bungeecord'], 'platform' => 'WATERFALL', 'store' => 'spigot'],
        'bungeecord' => ['label' => 'BungeeCord', 'game' => 'proxy', 'types' => ['plugin'], 'folder' => 'plugins', 'loaders' => ['bungeecord'], 'store' => 'spigot'],
        'fabric' => ['label' => 'Fabric', 'game' => 'minecraft', 'types' => self::MODS, 'folder' => 'mods', 'loaders' => ['fabric'], 'store' => 'mods'],
        'quilt' => ['label' => 'Quilt', 'game' => 'minecraft', 'types' => self::MODS, 'folder' => 'mods', 'loaders' => ['quilt', 'fabric'], 'store' => 'mods'],
        'forge' => ['label' => 'Forge', 'game' => 'minecraft', 'types' => self::MODS, 'folder' => 'mods', 'loaders' => ['forge'], 'store' => 'mods'],
        'neoforge' => ['label' => 'NeoForge', 'game' => 'minecraft', 'types' => self::MODS, 'folder' => 'mods', 'loaders' => ['neoforge'], 'store' => 'mods'],
        'sponge' => ['label' => 'Sponge', 'game' => 'minecraft', 'types' => self::PLUGINS, 'folder' => 'mods', 'loaders' => ['sponge']],
        'vanilla' => ['label' => 'Vanilla', 'game' => 'minecraft', 'types' => ['datapack', 'resourcepack', 'modpack'], 'folder' => null, 'loaders' => []],
        'rust' => ['label' => 'Rust', 'game' => 'rust', 'types' => ['plugin'], 'folder' => 'oxide/plugins', 'loaders' => []],
        'valheim' => ['label' => 'Valheim', 'game' => 'valheim', 'types' => ['mod'], 'folder' => 'BepInEx/plugins', 'loaders' => []],
    ];

    private const string VERSION = '/^\d{1,2}\.\d{1,2}(\.\d{1,2})?$/';

    /** @param list<string> $why where it was seen, in words of the page (setup.why.*) */
    private function __construct(
        public ?string $software,
        public ?string $game,
        public string $world,
        public bool $chosen,
        public array $why,
        public string $plugins = '',
    ) {}

    public static function of(Server $server, ?Node $node = null): self
    {
        $chosen = Extensions::settings('market')->forServer($server)->get('setup', []);
        $found = Cache::remember("market:setup:{$server->id}", 60, function () use ($server, $node): array {
            $found = self::look($server, $node ?? new Node($server));
            Cache::put("market:setup-before:{$server->id}", $found, 86400);

            return $found;
        });

        return self::settle($found, is_array($chosen) ? $chosen : []);
    }

    /**
     * For the first look at the page: what the last look found is said at once, without asking the node. The list of what is installed, asked at the
     * same moment, looks again and says when it is something else now (key()).
     */
    public static function soon(Server $server): self
    {
        $before = Cache::get("market:setup:{$server->id}") ?? Cache::get("market:setup-before:{$server->id}");
        if (! is_array($before)) {
            return self::of($server);
        }
        $chosen = Extensions::settings('market')->forServer($server)->get('setup', []);

        return self::settle($before, is_array($chosen) ? $chosen : []);
    }

    /** Two of them are the same when this is. */
    public function key(): string
    {
        return hash('xxh3', (string) json_encode($this->toArray()));
    }

    public static function choose(Server $server, ?string $software, ?string $game): void
    {
        Extensions::settings('market')->forServer($server)->set('setup', array_filter(['software' => $software, 'game' => $game]));
        self::forget($server);
    }

    public static function forget(Server $server): void
    {
        Cache::forget("market:setup:{$server->id}");
        Cache::forget("market:setup-before:{$server->id}");
    }

    /** May the page be there at all? Answered from the database alone, because every page of a server asks. */
    public static function concerns(Server $server): bool
    {
        $eggs = array_map(intval(...), (array) Extensions::settings('market')->get('eggs', []));
        if ($eggs !== []) {
            return in_array($server->egg_id, $eggs, true);
        }
        $about = strtolower($server->egg->name.' '.$server->startup);

        return in_array('eula', $server->egg->features ?? [], true) || preg_match('/minecraft|\.jar|velocity|bungee|rust(?!desk)|valheim/', $about) === 1;
    }

    /** @param array{software: ?string, game: ?string, world: string, why: list<string>, plugins: string} $found */
    public static function settle(array $found, array $chosen = []): self
    {
        $software = $chosen['software'] ?? null;
        $game = $chosen['game'] ?? null;

        return new self(
            isset(self::SOFTWARE[$software]) ? $software : $found['software'],
            is_string($game) && preg_match(self::VERSION, $game) ? $game : $found['game'],
            $found['world'],
            $software !== null || $game !== null,
            $found['why'],
            $found['plugins'],
        );
    }

    /** @return array{software: ?string, game: ?string, world: string, why: list<string>, plugins: string} */
    public static function look(Server $server, Node $node): array
    {
        $root = $node->folder('');
        $has = fn (string ...$names): bool => array_any($names, fn (string $name): bool => isset($root[$name]));
        $software = $game = null;
        $why = [];

        if ($has('RustDedicated', 'RustDedicated_Data')) {
            [$software, $why] = ['rust', ['files']];
        } elseif ($has('valheim_server.x86_64', 'valheim_server_Data')) {
            [$software, $why] = ['valheim', ['files']];
        }
        // Folders and notes of earlier software stay behind after a change (.fabric, version_history.json). The server file does not lie,
        // and the extension Versions has read it.
        if ($software === null && ($is = self::serverFile($server)) !== null) {
            [$software, $game, $why] = [$is['software'], $is['game'], ['jar']];
        }
        if ($software === null && $has('version_history.json') && ($said = json_decode($node->text('version_history.json') ?? '', true)['currentVersion'] ?? null)) {
            [$software, $game] = self::history((string) $said, $has('purpur.yml'));
            $why = ['history'];
        }
        $jars = array_values(array_filter(array_keys($root), fn (string $name): bool => str_ends_with(strtolower($name), '.jar')));
        if ($software === null) {
            $software = match (true) {
                $has('velocity.toml') => 'velocity',
                $has('waterfall.yml') => 'waterfall',
                $has('quilt-server-launch.jar', '.quilt') => 'quilt',
                $has('fabric-server-launch.jar', '.fabric', 'fabric-server-launcher.properties') => 'fabric',
                $has('libraries') && $node->folder('libraries/net/neoforged/neoforge') !== [] => 'neoforge',
                $has('libraries') && $node->folder('libraries/net/minecraftforge/forge') !== [] => 'forge',
                $has('modules.yml') && ! $has('server.properties') => 'bungeecord',
                $has('purpur.yml') => 'purpur',
                $has('paper.yml', 'paper-global.yml') || $node->stat('config/paper-global.yml') !== null => 'paper',
                $has('spigot.yml') => 'spigot',
                $has('bukkit.yml') => 'bukkit',
                default => null,
            };
            $why = $software === null ? [] : ['files'];
        }
        foreach ($software === null ? $jars : [] as $jar) {
            if ($software = self::named($jar)) {
                $why = ['jar'];
                break;
            }
        }
        if ($software === null && ($software = self::named($server->egg->name.' '.$server->startup))) {
            $why = ['egg'];
        }
        if ($software === null && $has('server.properties')) {
            // Only one of the two folders says something; both or none could be anything.
            $software = ($has('versions') && ! $has('mods', 'plugins')) ? 'vanilla' : null;
            $why = $software === null ? [] : ['files'];
        }
        if ($game === null && in_array(self::SOFTWARE[$software]['game'] ?? 'minecraft', ['minecraft'], true)) {
            [$game, $from] = self::version($server, $node, $software, $jars);
            $why = array_values(array_unique([...$why, ...($from === null ? [] : [$from])]));
        }

        return ['software' => $software, 'game' => $game, 'world' => self::world($node), 'why' => $why,
            'plugins' => $software === 'rust' && ($node->stat('carbon')['folder'] ?? false) && ! isset($root['oxide']) ? 'carbon/plugins' : ''];
    }

    /** What the server file is, as far as Versions knows it. Null: not installed, not read yet, or software Market does not know. @return array{software: string, game: ?string}|null */
    private static function serverFile(Server $server): ?array
    {
        if (! class_exists(\Versions\Running::class)) {
            return null;
        }
        $now = rescue(fn (): ?array => app(\Versions\Running::class)->known($server), null, false);
        $software = $now['software'] ?? null;
        if (($now['state'] ?? null) !== 'known' || ! isset(self::SOFTWARE[$software])) {
            return null;
        }
        // The number of a proxy is its own, not the one of a game.
        $game = self::SOFTWARE[$software]['game'] === 'minecraft' && preg_match(self::VERSION, (string) $now['version']) ? (string) $now['version'] : null;

        return ['software' => $software, 'game' => $game];
    }

    /** "git-Purpur-2062 (MC: 1.20.1)", "1.21.4-232-12d8fe0 (MC: 1.21.4)" @return array{?string, ?string} */
    public static function history(string $said, bool $purpur = false): array
    {
        $game = preg_match('/\(MC: ([\d.]+)\)/', $said, $found) || preg_match('/^(\d+\.\d+(?:\.\d+)?)-/', $said, $found) ? $found[1] : null;

        return [self::named($said) ?? ($purpur ? 'purpur' : 'paper'), $game !== null && preg_match(self::VERSION, $game) ? $game : null];
    }

    public static function named(string $text): ?string
    {
        foreach (['purpur', 'folia', 'velocity', 'waterfall', 'bungee' => 'bungeecord', 'neoforge', 'forge', 'quilt', 'fabric', 'sponge', 'paper', 'spigot', 'craftbukkit' => 'bukkit', 'vanilla', 'rustdedicated' => 'rust', 'valheim'] as $word => $software) {
            if (preg_match('/(?<![a-z])'.(is_int($word) ? $software : $word).'/i', $text)) {
                return $software;
            }
        }

        return preg_match('/^rust\b/i', $text) ? 'rust' : null;
    }

    /** @return array{?string, ?string} */
    private static function version(Server $server, Node $node, ?string $software, array $jars): array
    {
        $root = $node->folder('');
        if ($software === 'forge' && isset($root['libraries'])) {
            foreach (array_reverse(array_keys($node->folder('libraries/net/minecraftforge/forge'))) as $name) {
                if (preg_match('/^(\d+\.\d+(?:\.\d+)?)-/', (string) $name, $found)) {
                    return [$found[1], 'files'];
                }
            }
        }
        if ($software === 'neoforge' && isset($root['libraries']) && ($known = array_keys($node->folder('libraries/net/neoforged/neoforge')))) {
            usort($known, version_compare(...));
            if ($game = self::neoforge((string) end($known))) {
                return [$game, 'files'];
            }
        }
        foreach (['versions', 'libraries/net/fabricmc/intermediary'] as $folder) {
            $all = isset($root[explode('/', $folder)[0]]) ? array_values(array_filter(array_map(strval(...), array_keys($node->folder($folder))), fn (string $name): bool => preg_match(self::VERSION, $name) === 1)) : [];
            if ($all !== []) {
                usort($all, version_compare(...));

                return [end($all), 'files'];
            }
        }
        foreach ($jars as $jar) {
            if (preg_match('/(?<![\d.])(1\.\d{1,2}(?:\.\d{1,2})?|2[6-9]\.\d{1,2}(?:\.\d{1,2})?)(?![\d])/', $jar, $found)) {
                return [$found[1], 'jar'];
            }
        }
        foreach ($server->variables as $variable) {
            $value = (string) ($variable->server_value ?? $variable->default_value ?? '');
            if (preg_match('/^(MINECRAFT|MC|VANILLA|GAME|PAPER|FABRIC_MC|SERVER)_?VERSION$/', $variable->env_variable) && preg_match(self::VERSION, $value)) {
                return [$value, 'egg'];
            }
        }

        return [null, null];
    }

    /** 21.1.77 is made for 1.21.1, 21.0.5 for 1.21, and since the year numbers 26.1.2.8 for 26.1.2. */
    public static function neoforge(string $version): ?string
    {
        if (! preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $part)) {
            return null;
        }
        $game = (int) $part[1] >= 26 ? "$part[1].$part[2].$part[3]" : "1.$part[1].$part[2]";

        return preg_replace('/\.0$/', '', $game);
    }

    private static function world(Node $node): string
    {
        $name = Properties::read($node->text('server.properties') ?? '')['level-name'] ?? '';

        return Names::isPath($name) ? $name : 'world';
    }

    /** @return array<string, mixed> */
    public function about(): array
    {
        return self::SOFTWARE[$this->software] ?? ['label' => '', 'game' => 'minecraft', 'types' => [], 'folder' => null, 'loaders' => []];
    }

    /** @return list<string> */
    public function types(): array
    {
        return $this->about()['types'];
    }

    /** The folder things of this kind belong into; null for what is no file on the server. */
    public function folderFor(string $type): ?string
    {
        return match ($type) {
            'plugin', 'mod' => $this->plugins !== '' ? $this->plugins : $this->about()['folder'],
            'datapack' => $this->world.'/datapacks',
            default => null,
        };
    }

    /** What a version has to be made for. @return list<string> */
    public function loadersFor(string $type): array
    {
        return match ($type) {
            'datapack' => ['datapack'],
            'resourcepack' => ['minecraft'],
            default => $this->about()['loaders'],
        };
    }

    /** yes, version (made for another one), software (made for something else) @param array{games: list<string>, loaders: list<string>} $version */
    public function fits(array $version, string $type): string
    {
        $loaders = $this->loadersFor($type);
        if ($version['loaders'] !== [] && $loaders !== [] && array_intersect($loaders, $version['loaders']) === []) {
            return 'software';
        }
        if ($this->game === null || $version['games'] === []) {
            return $version['games'] === [] && $this->about()['game'] === 'minecraft' ? 'unknown' : 'yes';
        }
        // "1.21" in a Spigot list means every 1.21; Modrinth and Hangar name each one.
        $wide = ($version['wide'] ?? false) && in_array(implode('.', array_slice(explode('.', $this->game), 0, 2)), $version['games'], true);

        return $wide || in_array($this->game, $version['games'], true) ? 'yes' : 'version';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['software' => $this->software, 'label' => $this->about()['label'], 'game' => $this->game, 'kind' => $this->about()['game'], 'chosen' => $this->chosen, 'why' => $this->why, 'types' => $this->types(), 'folder' => $this->folderFor('plugin'), 'world' => $this->world];
    }
}
