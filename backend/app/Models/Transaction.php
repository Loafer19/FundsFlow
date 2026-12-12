<?php

namespace App\Models;

use App\Enums\TransactionSource;
use App\Support\TransferData;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transaction extends Model
{
    use HasFactory;

    public const KIND_STANDARD = 'standard';

    /** Money moved between two account tags: amount > 0, a 'from' and a 'to' tag link; not income or expense. */
    public const KIND_TRANSFER = 'transfer';

    public const KINDS = [self::KIND_STANDARD, self::KIND_TRANSFER];

    public const LINK_FROM = 'from';

    public const LINK_TO = 'to';

    /** A transfer fee's category tag (link amount = the fee); see TagSplits. */
    public const LINK_FEE = 'fee';

    protected $fillable = [
        'at',
        'amount',
        'kind',
        'note',
        'source',
        'external_source',
        'external_id',
        'external_meta',
        'import_batch_id',
        'transaction_type_id',
        'data',
        'location',
    ];

    protected $attributes = [
        'kind' => self::KIND_STANDARD,
    ];

    protected $casts = [
        'at' => 'datetime',
        'amount' => 'decimal:2',
        'source' => TransactionSource::class,
        'external_meta' => 'array',
        'data' => 'array',
        'location' => 'array',
    ];

    /**
     * Transactions dated on calendar days [from, to], both inclusive. `at` holds the
     * user's wall-clock time (no timezone conversion), so the days are the user's days;
     * the upper bound is the start of the day after `to`, so everything logged on `to`
     * counts (a bare 'Y-m-d' bound would mean midnight and drop the rest of that day).
     *
     * @param Builder<Transaction> $query
     */
    public function scopeOnDays(Builder $query, \DateTimeInterface|string $from, \DateTimeInterface|string $to): void
    {
        $fromDay = Carbon::parse($from)->toDateString();
        $nextDay = Carbon::parse($to)->addDay()->toDateString();

        $query->where('at', '>=', $fromDay . ' 00:00:00')->where('at', '<', $nextDay . ' 00:00:00');
    }

    public function isTransfer(): bool
    {
        return $this->kind === self::KIND_TRANSFER;
    }

    /**
     * Income and expenses only: everything that is not a transfer. Totals, limits, goals, charts and
     * reports aggregate through this scope (or isTransfer() on a loaded collection).
     *
     * @param Builder<Transaction> $query
     */
    public function scopeStandard(Builder $query): void
    {
        $query->where('kind', self::KIND_STANDARD);
    }

    /**
     * @param Builder<Transaction> $query
     */
    public function scopeTransfers(Builder $query): void
    {
        $query->where('kind', self::KIND_TRANSFER);
    }

    /** Tag id on a side of a transfer ('from' / 'to'); null on a standard transaction. */
    public function transferTagId(string $side): ?int
    {
        if (!$this->isTransfer()) {
            return null;
        }

        return TransferData::side($this->tags, $side);
    }

    /**
     * @return BelongsTo<User, Transaction>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsToMany<Tag, Transaction>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot(['role', 'amount'])->withTrashed();
    }

    /**
     * The type (archived ones too: their transactions keep it).
     *
     * @return BelongsTo<TransactionType, Transaction>
     */
    public function transactionType(): BelongsTo
    {
        return $this->belongsTo(TransactionType::class, 'transaction_type_id')->withTrashed();
    }

    /**
     * @return HasMany<TransactionAttachment, Transaction>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(TransactionAttachment::class);
    }
}
