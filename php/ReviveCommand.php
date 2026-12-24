<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Console\Command;

final class ReviveCommand extends Command
{
    protected $signature = 'market:revive';

    protected $description = 'Goes on with changes that stopped half way, for example when the panel was restarted';

    public function handle(): int
    {
        Change::stalled()->pluck('id')->each(fn (int $id) => ChangeJob::dispatch($id));

        return self::SUCCESS;
    }
}
