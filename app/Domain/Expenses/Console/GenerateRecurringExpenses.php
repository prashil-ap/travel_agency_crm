<?php

namespace App\Domain\Expenses\Console;

use App\Domain\Expenses\Services\RecurringExpenseGenerator;
use Illuminate\Console\Command;

class GenerateRecurringExpenses extends Command
{
    protected $signature = 'expenses:generate-recurring';

    protected $description = 'Create draft expenses from due recurring schedules (drafts only; nothing is posted)';

    public function handle(RecurringExpenseGenerator $generator): int
    {
        $this->info('Created '.$generator->runAll().' draft expense(s).');

        return self::SUCCESS;
    }
}
