<?php

namespace App\Models;

use Carbon\Carbon;
use Database\Seeders\DefaultTagsSeeder;
use Database\Seeders\DefaultTransactionTypesSeeder;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    use HasApiTokens, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    public const AUTH_PROVIDERS = [
        'google',
        'github',
    ];

    public const DEFAULT_PREFERENCES = [
        'moneyFormat' => 'uk-UA',
        'dateFormat' => 'DD.MM.YYYY',
        'decimals' => true,
        'timezone' => 'Europe/Kyiv',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'preferences',
    ];

    /**
     * @var list<string>
     */
    protected $appends = ['has_password'];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'email_verified_at',
        // Admin-only fields stay out of /auth/me and other API payloads.
        'is_admin',
        'ai_daily_limit',
        'blocked_at',
        'app_authentication_secret',
        'app_authentication_recovery_codes',
        'created_at',
        'updated_at',
    ];

    /**
     * Admin panel (/admin): admins only, and never a blocked account.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_admin && !$this->isBlocked();
    }

    /**
     * A password the user chose (see the password_set_at migration), not the random one OAuth sign-ups get.
     */
    public function hasPassword(): bool
    {
        return $this->password_set_at !== null;
    }

    /**
     * Login methods the user could still sign in with if $without were unlinked: a chosen password,
     * Google, GitHub, Telegram.
     */
    public function loginMethodsWithout(?string $without = null): int
    {
        $others = $this->identities()->when($without, fn ($query) => $query->where('provider', '!=', $without))->count();

        return $others + ($this->hasPassword() ? 1 : 0);
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    /**
     * @return array{moneyFormat: string, dateFormat: string, decimals: bool, timezone: string}
     */
    public function resolvedPreferences(): array
    {
        return array_merge(self::DEFAULT_PREFERENCES, $this->preferences ?? []);
    }

    public function moneyFormat(): string
    {
        return (string) ($this->resolvedPreferences()['moneyFormat'] ?? self::DEFAULT_PREFERENCES['moneyFormat']);
    }

    public function dateFormat(): string
    {
        return (string) ($this->resolvedPreferences()['dateFormat'] ?? self::DEFAULT_PREFERENCES['dateFormat']);
    }

    public function showDecimals(): bool
    {
        return (bool) ($this->resolvedPreferences()['decimals'] ?? self::DEFAULT_PREFERENCES['decimals']);
    }

    public function timezone(): string
    {
        $timezone = (string) ($this->resolvedPreferences()['timezone'] ?? self::DEFAULT_PREFERENCES['timezone']);

        try {
            new \DateTimeZone($timezone);
        } catch (\Exception) {
            return self::DEFAULT_PREFERENCES['timezone'];
        }

        return $timezone;
    }

    public function nowInTimezone(): Carbon
    {
        return now($this->timezone());
    }

    public function todayDateString(): string
    {
        return $this->nowInTimezone()->toDateString();
    }

    /**
     * @return HasMany<Tag, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * @return HasMany<TransactionType, $this>
     */
    public function transactionTypes(): HasMany
    {
        return $this->hasMany(TransactionType::class);
    }

    /**
     * "My cards" on Analytics, in display order.
     *
     * @return HasMany<DashboardCard, $this>
     */
    public function dashboardCards(): HasMany
    {
        return $this->hasMany(DashboardCard::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<MetricTracker, User>
     */
    public function metricTrackers(): HasMany
    {
        return $this->hasMany(MetricTracker::class)->orderBy('id');
    }

    /**
     * @return HasMany<Identity, $this>
     */
    /**
     * Where the account came from (landing campaign), stored once at sign-up.
     *
     * @return HasOne<UserAttribution, $this>
     */
    public function attribution(): HasOne
    {
        return $this->hasOne(UserAttribution::class);
    }

    public function identities(): HasMany
    {
        return $this->hasMany(Identity::class);
    }

    /**
     * @return HasMany<TransactionAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(TransactionAttachment::class);
    }

    /**
     * @return HasMany<Budget, $this>
     */
    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    /**
     * @return HasMany<RecurringTransaction, $this>
     */
    public function recurringTransactions(): HasMany
    {
        return $this->hasMany(RecurringTransaction::class);
    }

    /**
     * @return HasMany<SupportTicket, $this>
     */
    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    /**
     * @return HasOne<MonobankConnection, $this>
     */
    public function monobankConnection(): HasOne
    {
        return $this->hasOne(MonobankConnection::class);
    }

    /**
     * @return HasMany<MonobankTagRule, $this>
     */
    public function monobankTagRules(): HasMany
    {
        return $this->hasMany(MonobankTagRule::class);
    }

    /**
     * @return HasMany<ImportBatch, $this>
     */
    public function importBatches(): HasMany
    {
        return $this->hasMany(ImportBatch::class);
    }

    /**
     * @return HasMany<ImportTemplate, $this>
     */
    public function importTemplates(): HasMany
    {
        return $this->hasMany(ImportTemplate::class);
    }

    /**
     * @return HasMany<UserEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(UserEvent::class);
    }

    /**
     * Serialized as has_password so the web app knows whether unlinking a login method is safe.
     */
    public function getHasPasswordAttribute(): bool
    {
        return $this->hasPassword();
    }

    public function memories(): HasMany
    {
        return $this->hasMany(Memory::class);
    }

    /** Whether the assistant may save guesses about the user (Settings → Assistant memory). On by default. */
    public function wantsMemoryInferences(): bool
    {
        $prefs = $this->preferences ?? [];

        return !array_key_exists('memoryInferences', $prefs) || (bool) $prefs['memoryInferences'];
    }

    protected static function booted(): void
    {
        static::created(function (User $user) {
            DB::transaction(function () use ($user) {
                (new DefaultTagsSeeder)->run($user);

                // Starter types (Fuel, Groceries, …) must never block a signup.
                try {
                    (new DefaultTransactionTypesSeeder)->run($user);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'preferences' => 'array',
            'is_admin' => 'boolean',
            'ai_daily_limit' => 'integer',
            'blocked_at' => 'datetime',
            'password_set_at' => 'datetime',
            'last_active_at' => 'datetime',
            'onboarding_completed_at' => 'datetime',
            'first_transaction_at' => 'datetime',
            'telegram_linked_at' => 'datetime',
        ];
    }
}
