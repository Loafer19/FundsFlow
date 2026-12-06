<?php

namespace App\Http\Controllers;

use App\Actions\Campaigns\RecordLandingVisitAction;
use App\Support\CampaignToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public beacon from the landing: POST /api/public/visits (same origin through Caddy). Stores no IP.
 */
class LandingVisitController extends Controller
{
    public function store(Request $request, RecordLandingVisitAction $action): JsonResponse
    {
        $data = $request->validate([
            'visitor_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/'],
            'utm_source' => ['nullable', 'string', 'max:200'],
            'utm_medium' => ['nullable', 'string', 'max:200'],
            'utm_campaign' => ['nullable', 'string', 'max:200'],
            'utm_content' => ['nullable', 'string', 'max:200'],
            'referrer' => ['nullable', 'string', 'max:2000'],
        ]);

        $token = $action->execute($request, $data);

        return response()
            ->json([
                'token' => $token,
                'start' => $token ? CampaignToken::payload($token) : null,
            ])
            ->header('Cache-Control', 'no-store');
    }
}
