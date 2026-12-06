<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserAttribution extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    /**
     * Same "utm_source=x&utm_medium=paid&…" form the web sign-up sends as users.signup_source,
     * so a Telegram sign-up through the landing reads the same way in the users table.
     */
    public function sourceLabel(): ?string
    {
        $utm = collect(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'])
            ->filter(fn (string $key): bool => filled($this->{$key}))
            ->map(fn (string $key): string => $key . '=' . $this->{$key})
            ->implode('&');
        $referrer = $this->referrer_host ? 'referrer=' . $this->referrer_host : '';

        return collect([$utm, $referrer])->filter()->implode(' | ') ?: null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<LandingVisit, $this>
     */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(LandingVisit::class, 'landing_visit_id');
    }
}
