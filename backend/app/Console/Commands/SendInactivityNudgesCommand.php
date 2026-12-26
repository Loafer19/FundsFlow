<?php

namespace App\Console\Commands;

use App\Channels\Telegram\InactivityNudge;
use Illuminate\Console\Command;

class SendInactivityNudgesCommand extends Command
{
    protected $signature = 'telegram:inactivity-nudge';

    protected $description = 'Send a gentle Telegram reminder to opted-in users with no entries for 3 days';

    public function handle(InactivityNudge $nudge): int
    {
        $this->info('Inactivity nudges sent: ' . $nudge->sendDue());

        return self::SUCCESS;
    }
}
