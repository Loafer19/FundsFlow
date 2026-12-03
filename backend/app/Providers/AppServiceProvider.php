<?php

namespace App\Providers;

use App\Models\Budget;
use App\Models\RecurringTransaction;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use App\Policies\BudgetPolicy;
use App\Policies\RecurringTransactionPolicy;
use App\Policies\TagPolicy;
use App\Policies\TransactionPolicy;
use App\Support\Monitoring\QueueFailureAlert;
use App\Support\ReportPrintToken;
use App\Support\TagTreeCache;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One tag hierarchy load per user per request/job (see TagTree::for).
        $this->app->scoped(TagTreeCache::class);
    }

    public function boot(): void
    {
        // TLS terminates at the proxy; generate https asset/route URLs when APP_URL is https.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        JsonResource::withoutWrapping();

        // Password reset mail links to the SPA; the token rides in the URL hash so it never
        // reaches server access logs or a Referer header.
        ResetPassword::toMailUsing(function (User $user, string $token): MailMessage {
            $url = rtrim((string) config('app.frontend_url'), '/') . '/#' . http_build_query([
                'reset_token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ]);
            $minutes = (int) config('auth.passwords.users.expire');

            return (new MailMessage)
                ->subject('Reset your FundsFlow password')
                ->line('We got a request to reset the password for your FundsFlow account.')
                ->action('Reset password', $url)
                ->line("This link expires in {$minutes} minutes.")
                ->line("If you didn't ask for this, you can ignore this email.");
        });

        Gate::policy(Tag::class, TagPolicy::class);
        Gate::policy(Transaction::class, TransactionPolicy::class);
        Gate::policy(Budget::class, BudgetPolicy::class);
        Gate::policy(RecurringTransaction::class, RecurringTransactionPolicy::class);

        // A failed queued job pings the admins in Telegram (throttled, see QueueFailureAlert).
        Queue::failing(fn (JobFailed $event) => app(QueueFailureAlert::class)->handle($event));

        // Scoped tokens are closed by default: a one-time `report:print` token authenticates
        // only GET report.print-data; full tokens (`*`: login, MCP) are unaffected.
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
                && ReportPrintToken::allows($token, request())
                // Blocked in /admin: every existing token (web, Mini App, MCP) stops working.
                && !($token->tokenable instanceof User && $token->tokenable->isBlocked()),
        );
    }
}
