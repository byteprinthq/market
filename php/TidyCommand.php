<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

final class TidyCommand extends Command
{
    protected $signature = 'market:tidy {--all : Also take away every restore point, on every server, before Market is removed}';

    protected $description = 'Takes away restore points, pictures and packs that are no longer needed';

    /** Is there anything of ours that can be too old? */
    public static function wanted(): bool
    {
        try {
            return is_dir(storage_path('app/private/market')) || Cache::has(Addons::SENT) || Change::query()->exists();
        } catch (\Illuminate\Database\QueryException) {
            return false;
        }
    }

    public function handle(): int
    {
        $days = max(1, (int) Extensions::settings('market')->get('keep_days', 14));
        $old = Change::query()->where('kept', true)->whereIn('status', ['done', 'failed', 'undone'])->when(! $this->option('all'), fn ($query) => $query->where('updated_at', '<', now()->subDays($days)));
        foreach ($old->with('server.node')->lazyById(50) as $change) {
            try {
                (new Node($change->server))->tidy($change->home());
                $change->timestamps = false;
                $change->update(['kept' => false]);
            } catch (Trouble) {
                $this->warn("{$change->server->name}: the node does not answer, tried again next time.");
            }
        }
        foreach (Change::query()->where('status', 'review')->where('updated_at', '<', now()->subDay())->get() as $change) {
            @unlink($change->pack());
            @unlink($change->side());
            $change->dropSent();
            $change->delete();
        }
        // Archives somebody has sent and then left.
        $sent = (array) Cache::get(Addons::SENT, []);
        foreach ($sent as $folder => [$id, $at]) {
            if ($this->option('all') || $at < time() - 86400) {
                $server = Server::query()->with('node')->find($id);
                rescue(fn () => $server === null ?: (new Node($server))->delete($folder), report: false);
                unset($sent[$folder]);
            }
        }
        $sent === [] ? Cache::forget(Addons::SENT) : Cache::put(Addons::SENT, $sent, 7 * 86400);
        Change::query()->where('kept', false)->whereNotIn('status', Change::BUSY)->where('updated_at', '<', now()->subDays(180))->delete();

        Merged::tidy($days);
        Thumbs::tidy((bool) $this->option('all'));
        // Nothing is created here: this may run as another user than the panel, whose folder it would then be.
        $size = 0;
        $folder = storage_path('app/private/market/pictures');
        $pictures = is_dir($folder) ? File::files($folder) : [];
        usort($pictures, fn ($a, $b): int => $b->getMTime() <=> $a->getMTime());
        foreach ($pictures as $picture) {
            $size += $picture->getSize();
            if ($this->option('all') || $size > 300 * 1024 * 1024 || $picture->getMTime() < time() - 7 * 86400) {
                @unlink($picture->getPathname());
            }
        }
        foreach (glob(storage_path('app/private/market/packs').'/*') ?: [] as $pack) {
            if (filemtime($pack) < time() - 2 * 86400) {
                @unlink($pack);
            }
        }

        // A worker that was killed could not clean up behind itself.
        foreach (glob(sys_get_temp_dir().'/'.Shelf::TEMP.'*') ?: [] as $left) {
            if (filemtime($left) < time() - 3600) {
                @unlink($left);
            }
        }

        return self::SUCCESS;
    }
}
