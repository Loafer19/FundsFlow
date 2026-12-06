<?php

namespace App\Actions\Campaigns;

use App\Models\LandingVisit;
use App\Models\User;
use App\Models\UserAttribution;
use App\Support\CampaignToken;

class AttributeUserAction
{
    /**
     * Stores where a NEW account came from. Call it only right after the user was created.
     * An unknown or malformed token is ignored (the user is simply not attributed), and a user
     * keeps the first attribution they got.
     */
    public function execute(User $user, ?string $token, string $channel): ?UserAttribution
    {
        if (!CampaignToken::isValid($token)) {
            return null;
        }

        $visit = LandingVisit::query()->where('token', $token)->first();

        if (!$visit) {
            return null;
        }

        return UserAttribution::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'landing_visit_id' => $visit->id,
                'channel' => $channel,
                'utm_source' => $visit->utm_source,
                'utm_medium' => $visit->utm_medium,
                'utm_campaign' => $visit->utm_campaign,
                'utm_content' => $visit->utm_content,
                'referrer_host' => $visit->referrer_host,
            ],
        );
    }
}
