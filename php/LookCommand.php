<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/** Looks for newer versions of what Market knows, server by server and slowly. It only counts them; nothing on a server is changed. */
final class LookCommand extends Command
{
    /** Minutes after which the rest waits for tomorrow. The next run then begins with those that waited longest. */
    private const int SPAN = 40;

    protected $signature = 'market:look {--server= : only this one, by its number}';

    protected $description = 'Looks for newer versions of installed plugins and mods';

    /** Switched on, and a server has something a newer version can be found for? It takes up to 40 minutes, so it never runs inside the scheduler. */
    public static function wanted(): bool
    {
        try {
            return (bool) Extensions::settings('market')->get('look', true) && (Known::query()->whereNotNull('origin')->exists() || Crossplay::query()->exists());
        } catch (\Illuminate\Database\QueryException) {
            return false;
        }
    }

    public function handle(): int
    {
        $end = microtime(true) + self::SPAN * 60;
        $ids = Known::query()->whereNotNull('origin')->when($this->option('server'), fn ($query, string $id) => $query->where('server_id', (int) $id))->distinct()->pluck('server_id')
            ->merge(Crossplay::query()->when($this->option('server'), fn ($query, string $id) => $query->where('server_id', (int) $id))->pluck('server_id'))->unique()
            ->sortBy(fn (int $id): int => (int) cache()->get("market:looked:$id", 0));
        $looked = $failed = 0;
        foreach ($ids as $id) {
            if (microtime(true) > $end) {
                break;
            }
            $server = Server::query()->with('node')->find($id);
            if ($server === null || $server->status !== null || ! Setup::concerns($server) || ! Allowed::open($server)) {
                continue;
            }
            cache()->put("market:looked:$id", time(), 30 * 86400);
            try {
                $node = new Node($server);
                $setup = Setup::of($server, $node);
                (new Shelf($server, $setup, $node))->updates();
                if (($row = Crossplay::of($server)) !== null) {
                    Look::cross($server, count(array_filter(array_column($row->state($server, $node, Crossplay::plan($server, $setup, $node))['files'], 'newer'))));
                }
                $looked++;
            } catch (Trouble) {
                $failed++;
            }
            gc_collect_cycles();
            // The sources are free for everybody; nobody waits for this.
            Sleep::for(300)->milliseconds();
        }
        $this->info("Looked at $looked servers".($failed > 0 ? ", $failed did not answer" : '').'.');

        return self::SUCCESS;
    }
}
