<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * A modpack that is on a server: which one, and every file as it was when the pack brought it.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $change_id
 * @property int|null $gone_by the change that took it off again
 * @property array{source: string, project: string, version: string, number: string, title: string, icon: ?string, game: ?string, loader: ?string, before?: array<string, mixed>, folders?: list<array{0: string, 1: string}>, software?: ?int} $about
 * @property array<string, array{sum: ?string, size: ?int, modified: ?string, project: ?string, put: bool}> $files by path
 */
final class Packed extends Model
{
    protected $table = 'market_packs';

    protected $guarded = [];

    protected $casts = ['about' => 'array', 'files' => 'array', 'server_id' => 'integer', 'change_id' => 'integer', 'gone_by' => 'integer'];

    /** The pack that is on the server now. One whose change was taken back, or stopped halfway, does not count. */
    public static function current(Server $server): ?self
    {
        $found = self::query()->where('server_id', $server->id)->whereNull('gone_by')
            ->where(fn ($query) => $query->whereNull('change_id')->orWhereIn('change_id', Change::query()->where('server_id', $server->id)->where('kind', 'pack')->where('status', 'done')->select('id')))
            ->latest('id')->first();

        return $found ?? self::fromBefore($server);
    }

    /** Packs from before this table: the steps of their change still know what they brought, but not the sums of the settings. */
    private static function fromBefore(Server $server): ?self
    {
        $change = Change::query()->where('server_id', $server->id)->where('kind', 'pack')->where('status', 'done')->latest('id')->first();
        // One that has a line here was taken off with it.
        if ($change === null || self::query()->where('change_id', $change->id)->exists()) {
            return null;
        }
        $files = [];
        foreach ($change->steps()->whereIn('act', ['put', 'entry'])->where('done', true)->get() as $step) {
            $files[$step->path] = ['sum' => $step->act === 'put' ? $step->data['sums']['sha1'] ?? null : null, 'size' => null, 'modified' => null, 'project' => self::project((string) ($step->data['url'] ?? '')), 'put' => $step->act === 'put'];
        }

        // Its picture stands in the change as an address of ours, with the real one in it.
        parse_str((string) parse_url((string) ($change->about['icon'] ?? ''), PHP_URL_QUERY), $asked);

        return self::query()->forceCreate(['created_at' => $change->updated_at, 'server_id' => $server->id, 'change_id' => $change->id, 'files' => $files, 'about' => [
            'source' => 'modrinth', 'project' => (string) ($change->about['project'] ?? ''), 'version' => '', 'number' => (string) ($change->about['number'] ?? ''), 'title' => (string) $change->about['title'], 'icon' => is_string($asked['of'] ?? null) ? $asked['of'] : null,
            'game' => $change->about['review']['game'] ?? null, 'loader' => $change->about['review']['loader'] ?? null,
        ]]);
    }

    /** The project a file of Modrinth belongs to stands in its address. */
    public static function project(string $url): ?string
    {
        return preg_match('~^https://cdn\.modrinth\.com/data/([A-Za-z0-9]{8})/~', $url, $found) === 1 ? $found[1] : null;
    }

    /** Has nobody touched this file since the pack brought it? Null: not known. */
    public static function untouched(array $file, ?array $there): ?bool
    {
        return $there === null ? false : ($file['size'] === null ? null : $file['size'] === $there['size'] && $file['modified'] === $there['modified']);
    }

    /** @return array<string, mixed> for the page */
    public function toShow(): array
    {
        $before = $this->about['before'] ?? null;

        return ['title' => $this->about['title'], 'number' => $this->about['number'], 'source' => $this->about['source'], 'project' => $this->about['project'], 'icon' => $this->about['icon'] === null ? null : Page::picture($this->about['icon']),
            'files' => count($this->files), 'since' => $this->created_at?->toIso8601String(), 'before' => $before === null ? null : trim(($before['name'] ?? '').' '.($before['version'] ?? ''))];
    }
}
