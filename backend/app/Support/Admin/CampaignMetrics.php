<?php

namespace App\Support\Admin;

use App\Models\LandingVisit;
use App\Models\UserAttribution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Numbers for /admin → Campaigns: landing visits (landing_visits) against accounts created
 * through them (user_attributions), by utm_campaign + utm_content over the dashboard period.
 * Conversion = sign-ups per unique visitor in the period.
 */
class CampaignMetrics
{
    public const NONE = '(none)';

    /**
     * @return list<array{campaign: string, content: string, visits: int, visitors: int, signups: int, conversion: ?float, first_seen: ?string, last_seen: ?string}>
     */
    public static function rows(int $days): array
    {
        $since = DashboardMetrics::periodStart($days);
        $rows = [];

        $visits = LandingVisit::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('utm_campaign, utm_content, COUNT(*) as visits, COUNT(DISTINCT visitor_hash) as visitors, MIN(created_at) as first_seen, MAX(created_at) as last_seen')
            ->groupBy('utm_campaign', 'utm_content')
            ->get();

        foreach ($visits as $v) {
            $rows[self::key($v->utm_campaign, $v->utm_content)] = [
                'campaign' => $v->utm_campaign ?? self::NONE,
                'content' => $v->utm_content ?? self::NONE,
                'visits' => (int) $v->visits,
                'visitors' => (int) $v->visitors,
                'signups' => 0,
                'first_seen' => $v->first_seen,
                'last_seen' => $v->last_seen,
            ];
        }

        $signups = UserAttribution::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('utm_campaign, utm_content, COUNT(*) as signups, MIN(created_at) as first_seen, MAX(created_at) as last_seen')
            ->groupBy('utm_campaign', 'utm_content')
            ->get();

        foreach ($signups as $s) {
            $key = self::key($s->utm_campaign, $s->utm_content);
            $row = $rows[$key] ?? [
                'campaign' => $s->utm_campaign ?? self::NONE,
                'content' => $s->utm_content ?? self::NONE,
                'visits' => 0,
                'visitors' => 0,
                'signups' => 0,
                'first_seen' => $s->first_seen,
                'last_seen' => $s->last_seen,
            ];
            $row['signups'] = (int) $s->signups;
            $row['first_seen'] = min($row['first_seen'], $s->first_seen);
            $row['last_seen'] = max($row['last_seen'], $s->last_seen);
            $rows[$key] = $row;
        }

        return array_values(array_map(
            fn (array $r): array => $r + ['conversion' => $r['visitors'] > 0 ? round($r['signups'] / $r['visitors'] * 100, 1) : null],
            $rows,
        ));
    }

    /**
     * @return array{visits: int, visitors: int, signups: int, conversion: ?float}
     */
    public static function totals(int $days, bool $previous = false): array
    {
        $start = DashboardMetrics::periodStart($days);
        $from = $previous ? $start->subDays($days) : $start;
        $to = $previous ? $start : null;

        $visits = LandingVisit::query()
            ->where('created_at', '>=', $from)
            ->when($to, fn ($q) => $q->where('created_at', '<', $to))
            ->selectRaw('COUNT(*) as visits, COUNT(DISTINCT visitor_hash) as visitors')
            ->first();

        $signups = UserAttribution::query()
            ->where('created_at', '>=', $from)
            ->when($to, fn ($q) => $q->where('created_at', '<', $to))
            ->count();

        $visitors = (int) ($visits->visitors ?? 0);

        return [
            'visits' => (int) ($visits->visits ?? 0),
            'visitors' => $visitors,
            'signups' => $signups,
            'conversion' => $visitors > 0 ? round($signups / $visitors * 100, 1) : null,
        ];
    }

    /**
     * Previous period of the same length (for the trend arrows).
     *
     * @return array{visits: int, visitors: int, signups: int, conversion: ?float}
     */
    public static function previousTotals(int $days): array
    {
        return self::totals($days, previous: true);
    }

    /**
     * @return array{visits: array<string, int>, signups: array<string, int>} Y-m-d => count
     */
    public static function perDay(int $days): array
    {
        return [
            'visits' => self::dayCounts(LandingVisit::query(), $days),
            'signups' => self::dayCounts(UserAttribution::query(), $days),
        ];
    }

    /**
     * @param Builder<Model> $query
     * @return array<string, int>
     */
    private static function dayCounts(Builder $query, int $days): array
    {
        $out = DashboardMetrics::emptyDays($days);

        $rows = $query
            ->where('created_at', '>=', DashboardMetrics::periodStart($days))
            ->selectRaw('DATE(created_at) as day, COUNT(*) as aggregate')
            ->groupBy('day')
            ->pluck('aggregate', 'day');

        foreach ($rows as $day => $count) {
            if (array_key_exists((string) $day, $out)) {
                $out[(string) $day] = (int) $count;
            }
        }

        return $out;
    }

    private static function key(?string $campaign, ?string $content): string
    {
        return ($campaign ?? '') . "\0" . ($content ?? '');
    }
}
