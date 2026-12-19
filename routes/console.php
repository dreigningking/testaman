<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('app:send-subscription-expiry-notices')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('app:initiate-automatic-subscription-renewals')
    ->everyFifteenMinutes()
    ->withoutOverlapping(30);

Schedule::command('app:verify-pending-subscriptions')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

Schedule::command('app:send-unread-notification-reminders')
    ->daily()
    ->withoutOverlapping(60);
