<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('subscriptions:refresh-statuses')->hourly()->withoutOverlapping()->onOneServer();
