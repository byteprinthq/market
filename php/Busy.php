<?php

declare(strict_types=1);

namespace Market;

use Pterodactyl\Models\Server;

/** Is somebody working at this server already, here or in the extension Versions? */
final class Busy
{
    public static function check(Server $server): void
    {
        Change::free($server);
        if (Versioned::there() === 'yes' && \Versions\Change::runningOn($server)) {
            throw new Trouble('working', status: 409);
        }
    }
}
