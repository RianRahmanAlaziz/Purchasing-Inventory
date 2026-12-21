<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Console\Commands\RunPreventiveReminders;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('maintenance:preventive-reminders')
    ->name('maintenance-preventive-reminders-daily')
    ->dailyAt('08:00')->timezone('Asia/Jakarta')
    ->when(fn (): bool => RunPreventiveReminders::enabled())
    ->withoutOverlapping(60);

Schedule::command('maintenance:preventive-reminders --pending-only')
    ->name('maintenance-preventive-reminders-pending')
    ->everyFiveMinutes()->timezone('Asia/Jakarta')
    ->when(fn (): bool => RunPreventiveReminders::enabled())
    ->withoutOverlapping(60);
