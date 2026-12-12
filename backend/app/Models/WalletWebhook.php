<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's personal transaction webhook: phones post payments here (Apple Pay through an iOS Shortcuts
 * automation, Google Wallet notifications through MacroDroid or Tasker). See WalletWebhookService.
 */
class WalletWebhook extends Model
{
    protected $hidden = [
        'token_hash',
    ];

    protected $fillable = [
        'token_hash',
        'token_prefix',
        'enabled',
        'default_account_tag_id',
        'auto_match_tags',
        'last_received_at',
        'received_count',
    ];

    protected $attributes = [
        'enabled' => true,
        'auto_match_tags' => true,
        'received_count' => 0,
    ];

    public static function urlBase(): string
    {
        return rtrim((string) config('app.url'), '/') . '/api/webhooks/wallet';
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Tag, $this>
     */
    public function defaultAccount(): BelongsTo
    {
        return $this->belongsTo(Tag::class, 'default_account_tag_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return [
            'configured' => true,
            'enabled' => (bool) $this->enabled,
            'token_prefix' => $this->token_prefix,
            'default_account_tag_id' => $this->default_account_tag_id !== null ? (int) $this->default_account_tag_id : null,
            'auto_match_tags' => (bool) $this->auto_match_tags,
            'last_received_at' => $this->last_received_at?->toIso8601String(),
            'received_count' => (int) $this->received_count,
            'created_at' => $this->created_at?->toIso8601String(),
            'webhook_url_base' => self::urlBase(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function emptyStatus(): array
    {
        return [
            'configured' => false,
            'enabled' => false,
            'token_prefix' => null,
            'default_account_tag_id' => null,
            'auto_match_tags' => true,
            'last_received_at' => null,
            'received_count' => 0,
            'created_at' => null,
            'webhook_url_base' => self::urlBase(),
        ];
    }

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'auto_match_tags' => 'boolean',
            'default_account_tag_id' => 'integer',
            'received_count' => 'integer',
            'last_received_at' => 'datetime',
        ];
    }
}
