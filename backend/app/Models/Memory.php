<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Memory extends Model
{
    public const STATED = 'stated';

    public const INFERRED = 'inferred';

    protected $fillable = ['user_id', 'kind', 'body', 'claim_key', 'weight', 'supports', 'penalty', 'confirmed_at', 'dismissed_at'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** low | medium | high, for the settings list. */
    public function band(): string
    {
        return $this->kind === self::STATED || $this->weight >= 0.7 ? 'high' : ($this->weight >= 0.45 ? 'medium' : 'low');
    }

    protected function casts(): array
    {
        return [
            'weight' => 'float',
            'penalty' => 'float',
            'supports' => 'integer',
            'confirmed_at' => 'datetime',
            'dismissed_at' => 'datetime',
        ];
    }
}
