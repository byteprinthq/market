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
        foreach (Change::stalled()->get() as $change) {
            $change->outdated() && $change->update(['status' => 'reading']);
            ChangeJob::dispatch($change->id);
        }

        return self::SUCCESS;
    }
}
