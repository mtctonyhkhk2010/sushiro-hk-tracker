<?php

use Illuminate\Support\Facades\Schedule;

if (now()->hour >= 9 && now()->hour <= 22) {
    Schedule::command('app:get-stores-group-queues')->everyThirtySeconds();
}

if (now()->hour >= 9 && now()->hour <= 22) {
    Schedule::command('app:push-notification-for-queue')->everyTenSeconds();
}

Schedule::command('app:get-new-stores')->dailyAt('10:00');
Schedule::command('app:aggregate-store-stats --days=2')->hourlyAt(5)->between('10:00', '23:30')->withoutOverlapping();
Schedule::command('app:aggregate-store-stats --days=3')->dailyAt('00:15')->withoutOverlapping();
