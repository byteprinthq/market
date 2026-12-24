<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Database\Eloquent\Model;

/**
 * One file of a change. Each can be done again after a stop without harm, and each knows how to be taken back.
 *
 * @property int $id
 * @property string $act backup, aside, put, entry, unpack, rename or lines
 * @property string $path
 * @property array<string, mixed> $data
 * @property bool $done
 */
final class Step extends Model
{
    public $timestamps = false;

    protected $table = 'market_steps';

    protected $guarded = [];

    protected $casts = ['data' => 'array', 'done' => 'boolean'];

    public function note(array $more): void
    {
        $this->update(['data' => array_merge($this->data, $more)]);
    }
}
