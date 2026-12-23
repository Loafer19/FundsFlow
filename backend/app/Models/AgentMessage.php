<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentMessage extends Model
{
    protected $fillable = ['user_id', 'channel', 'role', 'kind', 'item_id', 'turn_id', 'ref', 'item', 'pending'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'item' => 'array',
            'pending' => 'array',
        ];
    }
}
