<?php

namespace App\Console\Commands;

use App\Services\ReturnReminderService;
use Illuminate\Console\Command;

class SendReturnRemindersCommand extends Command
{
    protected $signature = 'kitabi:send-return-reminders';

    protected $description = 'Dispatch daily return-deadline reminder notifications for all received borrow orders.';

    public function handle(ReturnReminderService $service): int
    {
        $sentCount = $service->syncAll();
        $this->info("Dispatched {$sentCount} return reminder notification(s).");

        return self::SUCCESS;
    }
}
