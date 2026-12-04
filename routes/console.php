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
    ->when(fn () => config('miniapp.token'));

Artisan::command('estimate:check-worker', function () {
    \Illuminate\Support\Facades\Cache::put('estimate:scheduler:last_seen', now()->toDateTimeString(), now()->addDay());
    if (config('queue.default') !== 'sync' && \Illuminate\Support\Facades\Cache::add('estimate:worker:probe', true, now()->addMinutes(30))) {
        \App\Jobs\EstimateWorkerCheck::dispatch();
    }
})->purpose('Record scheduler and queue health');

Artisan::command('estimate:sync-test-payments', function (\App\Support\ProposalPaymentSync $sync) {
    if (!\App\Support\ProposalPaymentGateway::enabled()) {
        return 0;
    }

    $attempts = \Illuminate\Support\Facades\DB::table('proposal_provider_payments')->where('status', 'pending')
        ->whereNotNull('external_id')->where(function ($query) {
            $query->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subMinutes(5));
        })->orderByRaw('CASE WHEN checked_at IS NULL THEN 0 ELSE 1 END')->orderBy('checked_at')->orderBy('created_at')->limit(20)->get();
    $failures = 0;
    foreach ($attempts as $attempt) {
        try {
            $sync->sync($attempt);
        } catch (\Illuminate\Http\Client\ConnectionException | \Illuminate\Http\Client\RequestException $failure) {
            $failures++;
        }
    }
    $this->info('Проверено: '.$attempts->count().'. Ошибок связи: '.$failures);

    return $failures > 0 ? 1 : 0;
})->purpose('Reconcile pending test payments with YooKassa');

\Illuminate\Support\Facades\Schedule::command('estimate:check-worker')->everyFiveMinutes()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('estimate:sync-test-payments')->everyFiveMinutes()->withoutOverlapping()
    ->when(fn () => \App\Support\ProposalPaymentGateway::enabled());
