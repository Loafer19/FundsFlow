<?php

use App\Console\Commands\CheckBudgetThresholdsCommand;
use App\Console\Commands\GenerateRecurringTransactionsCommand;
use App\Console\Commands\PruneAgentUploadsCommand;
use App\Console\Commands\QueueHeartbeatCommand;
use App\Console\Commands\RefreshMonobankJarsCommand;
use App\Console\Commands\SendInactivityNudgesCommand;
use App\Console\Commands\SendRecurringRemindersCommand;
use App\Console\Commands\SendWeeklyDigestCommand;
use App\Console\Commands\TelegramPinnedMonthCommand;
use App\Models\LandingVisit;
use Illuminate\Support\Facades\Schedule;

Schedule::command(CheckBudgetThresholdsCommand::class)->hourly()->withoutOverlapping();
Schedule::command(RefreshMonobankJarsCommand::class)->hourly();
Schedule::command(RefreshMonobankJarsCommand::class, ['--pending'])->everyFiveMinutes();
Schedule::command(SendWeeklyDigestCommand::class)->weeklyOn(1, '09:00')->withoutOverlapping();
Schedule::command(GenerateRecurringTransactionsCommand::class)->dailyAt('06:00')->withoutOverlapping();
// Day-before reminders go out from each user's local 18:00, so this runs every hour.
Schedule::command(SendRecurringRemindersCommand::class)->hourlyAt(5);
// Inactivity nudges go out from each user's local 20:00 if no entries for 3 days.
Schedule::command(SendInactivityNudgesCommand::class)->hourlyAt(10);
// Pinned month summary: a fresh pinned widget once a chat's month changes (local time).
Schedule::command(TelegramPinnedMonthCommand::class)->hourlyAt(2);
// Leftover one-time report:print tokens (normally revoked within seconds) and expired logins.
Schedule::command('sanctum:prune-expired --hours=24')->daily();
// Receipt photos sent to the web assistant whose Confirm card was never resolved.
Schedule::command(PruneAgentUploadsCommand::class)->hourly();
// Queue worker heartbeat (only when a worker is expected, see config/queue_monitor.php).
Schedule::command(QueueHeartbeatCommand::class)->everyMinute()->when(fn (): bool => (bool) config('queue_monitor.enabled'));
Schedule::command(QueueHeartbeatCommand::class, ['--check'])->everyFiveMinutes()->when(fn (): bool => (bool) config('queue_monitor.enabled'));

// Landing visits older than 180 days are dropped (user_attributions keeps its own copy of the UTM fields).
Schedule::call(fn () => LandingVisit::query()->where('created_at', '<', now()->subDays(180))->delete())->name('prune-landing-visits')->daily();
