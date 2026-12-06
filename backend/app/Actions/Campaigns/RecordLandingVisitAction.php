<?php

namespace App\Actions\Campaigns;

use App\Models\LandingVisit;
use App\Support\CampaignToken;
use Illuminate\Http\Request;

class RecordLandingVisitAction
{
    private const BOT_AGENT = '/bot|crawl|spider|slurp|preview|facebookexternalhit|embedly|headless|lighthouse|pagespeed|curl|wget|python-requests|monitor|uptime/i';

    private const COUNTRY_HEADERS = ['CF-IPCountry', 'CloudFront-Viewer-Country', 'X-Vercel-IP-Country', 'X-Country-Code'];

    /**
     * Records the visit (or finds the same one within the last 30 minutes) and returns its token.
     * Null for crawlers: they are not visitors, so they get no row and no token.
     *
     * @param array{visitor_id: string, utm_source?: ?string, utm_medium?: ?string, utm_campaign?: ?string, utm_content?: ?string, referrer?: ?string} $data
     */
    public function execute(Request $request, array $data): ?string
    {
        if (preg_match(self::BOT_AGENT, (string) $request->userAgent()) === 1) {
            return null;
        }

        $fields = [
            'visitor_hash' => hash_hmac('sha256', $data['visitor_id'], (string) config('app.key')),
            'utm_source' => self::clean($data['utm_source'] ?? null),
            'utm_medium' => self::clean($data['utm_medium'] ?? null),
            'utm_campaign' => self::clean($data['utm_campaign'] ?? null),
            'utm_content' => self::clean($data['utm_content'] ?? null),
        ];

        $existing = LandingVisit::query()
            ->where($fields)
            ->where('created_at', '>=', now()->subMinutes(LandingVisit::DEDUPE_MINUTES))
            ->orderByDesc('id')
            ->first();

        if ($existing) {
            return $existing->token;
        }

        return LandingVisit::create($fields + [
            'token' => CampaignToken::generate(),
            'referrer_host' => $this->referrerHost($data['referrer'] ?? null),
            'country' => $this->country($request),
            'language' => $this->language($request),
        ])->token;
    }

    /** Lowercased, printable, at most 100 characters; empty means null. */
    private static function clean(?string $value): ?string
    {
        $value = mb_strtolower(trim((string) preg_replace('/[^\P{C}]+/u', '', (string) $value)));

        return $value === '' ? null : mb_substr($value, 0, 100);
    }

    /** Host of document.referrer without "www.", and null for our own pages. */
    private function referrerHost(?string $referrer): ?string
    {
        $host = parse_url((string) $referrer, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            return null;
        }

        $host = (string) preg_replace('/^www\./', '', mb_strtolower($host));
        $own = array_filter([
            parse_url((string) config('app.frontend_url'), PHP_URL_HOST),
            parse_url((string) config('app.url'), PHP_URL_HOST),
        ]);

        if (in_array($host, array_map(fn ($h) => preg_replace('/^www\./', '', (string) $h), $own), true)) {
            return null;
        }

        return mb_substr($host, 0, 100);
    }

    /** From the CDN's country header when there is one. No GeoIP database, no IP stored. */
    private function country(Request $request): ?string
    {
        foreach (self::COUNTRY_HEADERS as $header) {
            $value = strtoupper(trim((string) $request->header($header)));

            if (preg_match('/^[A-Z]{2}$/', $value) === 1 && !in_array($value, ['XX', 'T1'], true)) {
                return $value;
            }
        }

        return null;
    }

    private function language(Request $request): ?string
    {
        $first = strtolower(trim(explode(',', (string) $request->header('Accept-Language'))[0]));
        $first = trim(explode(';', $first)[0]);

        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $first) === 1 ? $first : null;
    }
}
