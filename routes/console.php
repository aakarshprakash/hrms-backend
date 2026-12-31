<?php

use App\Console\Commands\AccrueLeaveBalances;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// All scheduled commands log their output and skip overlapping runs --
// a prior cron entry silently invoked schedule:run at a minute offset
// (*/15) that never lined up with hourlyAt(20) below, so mark-absentees
// went months without ever firing and nothing recorded that fact.
// appendOutputTo gives this a paper trail; withoutOverlapping is cheap
// insurance now that schedule:run itself is expected to run every minute.
$logPath = storage_path('logs/scheduler.log');

// Leave accrual by policy + year-end carry forward. Daily, because it is
// idempotent (one credit per balance per period): a missed run is simply
// caught up by the next one, and new joiners get balances the next day.
Schedule::command('hrms:accrue-leave-balances')
    ->dailyAt('00:30')
    ->withoutOverlapping(60)
    ->appendOutputTo($logPath);

// Subscriptions: trials ending, renewals with invoices, overdue payments.
Schedule::command('billing:run')
    ->dailyAt('01:00')
    ->withoutOverlapping(60)
    ->appendOutputTo($logPath);

// Notification outbox: email / SMS / WhatsApp that wasn't sent right after
// the request (provider down, process killed) is retried with backoff.
Schedule::command('notifications:dispatch')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->appendOutputTo($logPath);

// Heartbeat: proves the server cron really calls schedule:run. The biometric
// settings page shows "scheduler last ran N min ago" and warns when it is stale.
Schedule::call(fn () => Cache::forever('scheduler:last_run', now()->toIso8601String()))
    ->name('scheduler-heartbeat')
    ->everyMinute();

// Pull biometric device punches for every branch with sync enabled (today and
// yesterday, branch time). Every 5 minutes so a punch shows up within minutes.
// Every lock below has an expiry: without one Laravel keeps it 24h, so a single
// run killed by the host (timeout, memory) silently skipped the task for a day.
Schedule::command('biometric:sync')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo($logPath);

// Catch-up: devices that were offline upload old punches late; re-fetch the last
// 7 days nightly so those are not lost (storing is idempotent). India time: the app
// clock is UTC, where 02:15 was 07:45 IST -- the morning punch-in rush.
Schedule::command('biometric:sync --days=7')
    ->dailyAt('02:15')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(60)
    ->appendOutputTo($logPath);

// Short-staffing alerts: each rule is checked once its check time has passed (branch time).
Schedule::command('attendance:check-coverage')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo($logPath);

// The owner's daily attendance summary: each organisation at its own chosen time (default 10:30, its timezone).
Schedule::command('attendance:daily-summary')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo($logPath);

// Turn "no punch" into a real absent record. Hourly because the command decides
// per branch, in that branch's timezone, whether "yesterday" has elapsed; it is
// idempotent. Minute 30 (not 20) so it also fires when the host only allows a
// */15 cron, and well after a biometric sync has landed.
Schedule::command('attendance:mark-absentees')
    ->hourlyAt(30)
    ->withoutOverlapping(30)
    ->appendOutputTo($logPath);

// Nightly database backup: storage/app/backups/{db}-YYYY-MM-DD.sql.gz, at 02:00
// India time (20:30 UTC), keeping BACKUP_KEEP_DAYS days. Exits non-zero and
// emails BACKUP_NOTIFY_EMAIL on failure. Lock expires so a killed run can't block tomorrow's.
Schedule::command('backup:database')
    ->dailyAt('02:00')
    ->timezone(config('backup.timezone', 'Asia/Kolkata'))
    ->withoutOverlapping(120)
    ->onOneServer()
    ->appendOutputTo($logPath);

// Exits: the login stops working the day after the last working day (company time).
Schedule::command('exits:disable-logins')
    ->hourlyAt(40)
    ->withoutOverlapping(30)
    ->appendOutputTo($logPath);

// Enquiry follow-ups due or overdue: one message per person a day, from 09:00 organisation time.
Schedule::command('enquiries:remind')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo($logPath);
