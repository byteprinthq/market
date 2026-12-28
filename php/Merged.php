<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/**
 * Resource packs put together for a server, handed out by the panel under an address nobody can guess.
 *
 * @property int $id
 * @property string $uuid
 * @property int $server_id
 * @property list<array{source: string, project: string, version: string, title: string, number: string}> $packs highest first
 * @property string $sha1
 * @property int $size
 * @property bool $active the server names this one
 */
final class Merged extends Model
{
    /** So many packs at most in one. */
    public const int MOST = 10;

    protected $table = 'market_merged';

    protected $guarded = [];

    protected $casts = ['packs' => 'array', 'size' => 'integer', 'active' => 'boolean', 'server_id' => 'integer'];

    public static function may(): bool
    {
        return (bool) Extensions::settings('market')->get('merge', true);
    }

    /** What all packs of one may weigh together. The game itself takes no more than 250 MB. */
    public static function most(): int
    {
        return min(250, max(1, (int) Extensions::settings('market')->get('merge_mb', 100))) * 1024 * 1024;
    }

    public static function folder(): string
    {
        return Place::folder('merged');
    }

    public static function file(string $uuid): string
    {
        return self::folder()."/$uuid.zip";
    }

    public static function address(string $uuid): string
    {
        return rtrim((string) config('app.url'), '/')."/extensions/market/merged/$uuid.zip";
    }

    public static function current(Server $server): ?self
    {
        return self::query()->where('server_id', $server->id)->where('active', true)->latest('id')->first();
    }

    /** After every change of the line in server.properties, back or forth: which of ours does the server name now? */
    public static function settle(Server $server, Node $node): void
    {
        if (! self::query()->where('server_id', $server->id)->exists()) {
            return;
        }
        $url = Properties::read($node->text('server.properties') ?? '')['resource-pack'] ?? '';
        $now = preg_match('~/([0-9a-f-]{36})\.zip$~D', $url, $found) === 1 ? $found[1] : '';
        self::query()->where('server_id', $server->id)->where('active', true)->where('uuid', '!=', $now)->update(['active' => false, 'updated_at' => now()]);
        self::query()->where('server_id', $server->id)->where('uuid', $now)->update(['active' => true, 'updated_at' => now()]);
    }

    /** What no server names any more stays as long as its change can be taken back. Files without a row belong to servers that are gone. */
    public static function tidy(int $days): void
    {
        self::query()->where('active', false)->where('updated_at', '<', now()->subDays($days + 1))->delete();
        $known = array_fill_keys(self::query()->pluck('uuid')->all(), true);
        // Nothing is created here: this may run as another user than the panel.
        foreach (glob(storage_path('app/private/market/merged').'/*') ?: [] as $path) {
            if (! isset($known[substr(basename($path), 0, 36)]) && filemtime($path) < time() - 86400) {
                is_dir($path) ? \Illuminate\Support\Facades\File::deleteDirectory($path) : @unlink($path);
            }
        }
    }
}
