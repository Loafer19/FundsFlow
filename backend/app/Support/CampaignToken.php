<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The campaign token that links a landing visit to a Telegram /start. It travels as the start
 * payload "c_<token>": Telegram allows [A-Za-z0-9_-] and 64 characters at most, so a 12-char
 * token fits with plenty of room. Link codes (K7QM-2XPA) never look like this: no "c_" prefix.
 */
final class CampaignToken
{
    public const PREFIX = 'c_';

    public const LENGTH = 12;

    public static function generate(): string
    {
        return Str::random(self::LENGTH);
    }

    public static function payload(string $token): string
    {
        return self::PREFIX . $token;
    }

    /** The token inside a /start payload, or null when it is not a campaign payload. */
    public static function fromStartPayload(string $payload): ?string
    {
        return preg_match('/^' . self::PREFIX . '([A-Za-z0-9]{8,48})$/', trim($payload), $m) === 1 ? $m[1] : null;
    }

    /** Whether a bare token (sent by the web app) is well-formed. */
    public static function isValid(?string $token): bool
    {
        return is_string($token) && preg_match('/^[A-Za-z0-9]{8,48}$/', $token) === 1;
    }
}
