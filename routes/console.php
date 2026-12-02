<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('estimate:remind', function (\App\Support\ProposalReminders $reminders) {
    $this->info('Отправлено: '.$reminders->deliver());
})->purpose('Send contractor reminders to the configured Telegram chat');

\Illuminate\Support\Facades\Schedule::command('estimate:remind')->everyTenMinutes()->withoutOverlapping()
    ->when(fn () => config('miniapp.reminder_chat_id') && config('miniapp.token'));
