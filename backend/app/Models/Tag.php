<?php

namespace App\Models;

use App\Support\TagTreeCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Deleting archives it (soft delete): old transactions keep the tag.
 * Archiving a parent archives its children; restoring a parent leaves them archived.
 */
class Tag extends Model
{
    use HasFactory;
    use SoftDeletes;

    /** A category labels what money was for; an account (card, cash, jar) holds money and can send or receive a transfer. */
    public const ROLE_CATEGORY = 'category';

    public const ROLE_ACCOUNT = 'account';

    public const ROLES = [self::ROLE_CATEGORY, self::ROLE_ACCOUNT];

    protected $fillable = [
        'parent_id',
        'title',
        'emoji',
        'role',
        'initial_balance',
        'default_transaction_type_id',
    ];

    protected $attributes = [
        'role' => self::ROLE_CATEGORY,
    ];

    protected $casts = [
        'initial_balance' => 'decimal:2',
        'default_transaction_type_id' => 'integer',
    ];

    public function isAccount(): bool
    {
        return $this->role === self::ROLE_ACCOUNT;
    }

    /**
     * @return BelongsTo<User, Tag>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Type picked on a new transaction when this tag is chosen (and no type was chosen yet).
     *
     * @return BelongsTo<TransactionType, Tag>
     */
    public function defaultTransactionType(): BelongsTo
    {
        return $this->belongsTo(TransactionType::class, 'default_transaction_type_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Tag, Tag>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id')->withTrashed();
    }

    /**
     * @return HasMany<Tag>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return BelongsToMany<Transaction>
     */
    public function transactions(): BelongsToMany
    {
        return $this->belongsToMany(Transaction::class)->withPivot(['role', 'amount']);
    }

    protected static function booted(): void
    {
        // Keep TagTree::for() in step when tags are added, moved, archived or restored mid-request.
        $forget = static function (Tag $tag): void {
            if ($tag->user_id !== null) {
                app(TagTreeCache::class)->forget((int) $tag->user_id);
            }
        };

        static::saved($forget);
        static::deleted($forget);
        static::restored($forget);
        static::forceDeleted($forget);
    }
}
