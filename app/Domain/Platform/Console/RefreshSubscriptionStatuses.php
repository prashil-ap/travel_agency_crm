<?php

namespace App\Domain\Platform\Console;

use App\Domain\Platform\Services\SubscriptionService;
use Illuminate\Console\Attributes\AsCommand;
use Illuminate\Console\Command;

class RefreshSubscriptionStatuses extends Command
{
    protected $signature = 'subscriptions:refresh-statuses';

    protected $description = 'Move subscriptions into grace / expired states based on their dates';

    public function handle(SubscriptionService $service): int
    {
        $changed = $service->refreshStatuses();
        $this->info("Updated {$changed} subscription(s).");

        return self::SUCCESS;
    }
}
