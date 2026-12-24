<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Does a part of a change and hands the rest to the next one, because the panel's worker stops a job after a minute. */
final class ChangeJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 58;

    public function __construct(public readonly int $change) {}

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        $change = Change::query()->find($this->change);
        if ($change !== null) {
            (new Worker($change))->run();
        }
    }
}
