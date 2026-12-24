<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Database\Eloquent\Model;

/**
 * What we know about one file of a server. It counts only as long as size and date of the file are the same.
 *
 * @property int $server_id
 * @property string $path
 * @property int $size
 * @property string $modified
 * @property string|null $sha1
 * @property array{kind: string, name: string, version: string, text: string}|null $about what the file says about itself
 * @property array{source: string, project: string, slug: string, version: string, number: string, title: string, icon: ?string, link: string, date: string, type: string}|null $origin
 * @property int|null $change_id
 */
final class Known extends Model
{
    public $timestamps = false;

    protected $table = 'market_files';

    protected $guarded = [];

    protected $casts = ['about' => 'array', 'origin' => 'array', 'size' => 'integer', 'asked_at' => 'datetime'];

    /** @param array<string, mixed> $what */
    public static function keep(int $server, string $path, array $what): self
    {
        return self::query()->updateOrCreate(['server_id' => $server, 'path_key' => sha1($path)], ['path' => $path] + $what);
    }

    public static function at(int $server, string $path): ?self
    {
        return self::query()->where('server_id', $server)->where('path_key', sha1($path))->first();
    }

    public static function drop(int $server, string $path): ?array
    {
        $row = self::at($server, $path);
        $row?->delete();

        return $row?->carry();
    }

    /** What moves along with the file. @return array<string, mixed> */
    public function carry(): array
    {
        return ['sha1' => $this->sha1, 'about' => $this->about, 'origin' => $this->origin, 'change_id' => $this->change_id, 'asked_at' => $this->asked_at?->toDateTimeString()];
    }
}
