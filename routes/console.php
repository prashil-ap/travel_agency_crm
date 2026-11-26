<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('subscriptions:refresh-statuses')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('expenses:generate-recurring')->dailyAt('01:00')->withoutOverlapping()->onOneServer();
