<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

// Discovered by the console kernel while it boots, as in a project's app/Console/Commands.
final class PingCommand extends Command
{
    protected $signature = 'ping';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
