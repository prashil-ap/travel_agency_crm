<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('subscriptions:refresh-statuses')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('expenses:generate-recurring')->dailyAt('01:00')->withoutOverlapping()->onOneServer();
Schedule::command('notifications:financial-checks')->dailyAt('07:00')->withoutOverlapping()->onOneServer();
Schedule::command('backup:database')->dailyAt('02:00')->withoutOverlapping()->onOneServer();
