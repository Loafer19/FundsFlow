<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A number the user logs by hand ("My cards" → Metric tracker). A meter (kWh, km) counts what was used
 * between two readings; a snapshot (investments, savings) is a value at a date. A linked category tag
 * gives a meter its cost per unit. Shown on Analytics as a dashboard card of kind metric_tracker.
 */
class MetricTracker extends Model
{
    public const MODE_METER = 'meter';

    public const MODE_SNAPSHOT = 'snapshot';

    public const MODES = [self::MODE_METER, self::MODE_SNAPSHOT];

    public const MAX_TRACKERS = 30;

    protected $fillable = [
        'title',
        'unit',
        'mode',
        'tag_id',
    ];

    protected $attributes = [
        'mode' => self::MODE_METER,
    ];

    protected $casts = [
        'tag_id' => 'integer',
    ];

    public function isMeter(): bool
    {
        return $this->mode === self::MODE_METER;
    }

    /**
     * @return BelongsTo<User, MetricTracker>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Tag, MetricTracker>
     */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class)->withTrashed();
    }

    /**
     * Oldest first (the order deltas are computed in).
     *
     * @return HasMany<MetricReading, MetricTracker>
     */
    public function readings(): HasMany
    {
        return $this->hasMany(MetricReading::class, 'tracker_id')->orderBy('recorded_at')->orderBy('id');
    }
}
