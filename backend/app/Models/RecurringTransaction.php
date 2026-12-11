<?php

namespace App\Models;

use App\Enums\RecurringFrequency;
use App\Support\TransferData;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class RecurringTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'amount',
        'kind',
        'note',
        'transaction_type_id',
        'data',
        'frequency',
        'starts_at',
        'next_run_at',
        'ends_at',
        'active',
    ];

    protected $attributes = [
        'kind' => Transaction::KIND_STANDARD,
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'frequency' => RecurringFrequency::class,
        'starts_at' => 'date',
        'next_run_at' => 'date',
        'ends_at' => 'date',
        'active' => 'boolean',
        'data' => 'array',
    ];

    public function isTransfer(): bool
    {
        return $this->kind === Transaction::KIND_TRANSFER;
    }

    /** Tag id on a side of a recurring transfer ('from' / 'to'); null on a standard rule. */
    public function transferTagId(string $side): ?int
    {
        return $this->isTransfer() ? TransferData::side($this->tags, $side) : null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('role')->withTrashed();
    }

    /**
     * @return BelongsTo<TransactionType, $this>
     */
    public function transactionType(): BelongsTo
    {
        return $this->belongsTo(TransactionType::class)->withTrashed();
    }
}
