<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\SendDuePushBroadcasts;
use Illuminate\Console\Command;

final class SendDuePush extends Command
{
    protected $signature = 'push:send-due';

    protected $description = 'Send the scheduled announcements whose time has come';

    public function handle(SendDuePushBroadcasts $send): int
    {
        $this->info("{$send()} sent.");

        return self::SUCCESS;
    }
}
