<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One logged value of a metric tracker: a meter reading (12 760 kWh) or a snapshot (12 500 $) at a date.
 */
class MetricReading extends Model
{
    protected $fillable = [
        'value',
        'recorded_at',
        'note',
    ];

    protected $casts = [
        'value' => 'decimal:4',
        'recorded_at' => 'date',
    ];

    /**
     * @return BelongsTo<MetricTracker, MetricReading>
     */
    public function tracker(): BelongsTo
    {
        return $this->belongsTo(MetricTracker::class, 'tracker_id');
    }
}
