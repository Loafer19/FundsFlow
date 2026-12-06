<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One landing page visit (see RecordLandingVisitAction). No IP is stored: visitor_hash is an
 * HMAC of the random id the browser keeps in localStorage.
 */
class LandingVisit extends Model
{
    public const UPDATED_AT = null;

    /** The same visitor with the same UTM tuple inside this window is one visit. */
    public const DEDUPE_MINUTES = 30;

    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
