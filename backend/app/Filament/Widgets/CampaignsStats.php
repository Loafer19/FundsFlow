<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\HasDashboardPeriod;
use App\Support\Admin\CampaignMetrics;
use App\Support\Admin\DashboardMetrics;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Landing visits, unique visitors, sign-ups and conversion for the selected period (Campaigns page only).
 */
class CampaignsStats extends StatsOverviewWidget
{
    use HasDashboardPeriod;

    protected static bool $isDiscovered = false;

    protected ?string $pollingInterval = null;

    /**
     * @return null|array<string, ?int>|int
     */
    protected function getColumns(): int|array|null
    {
        return ['@sm' => 2, '@xl' => 4, '!@sm' => 2, '!@lg' => 4];
    }

    protected function getStats(): array
    {
        $days = $this->period();
        $now = CampaignMetrics::totals($days);
        $before = CampaignMetrics::previousTotals($days);
        $perDay = CampaignMetrics::perDay($days);

        return [
            $this->trendStat('Landing visits', $now['visits'], $before['visits'], $days)
                ->icon(Heroicon::OutlinedCursorArrowRays)
                ->chart(array_values($perDay['visits']))
                ->color('info'),
            Stat::make('Unique visitors', number_format($now['visitors']))
                ->description(number_format($before['visitors']) . " in the previous {$days} days")
                ->descriptionIcon(Heroicon::Users)
                ->icon(Heroicon::OutlinedUsers)
                ->color('gray'),
            $this->trendStat('Sign-ups', $now['signups'], $before['signups'], $days)
                ->icon(Heroicon::OutlinedUserPlus)
                ->chart(array_values($perDay['signups']))
                ->color('primary'),
            Stat::make('Conversion', $now['conversion'] === null ? '—' : $now['conversion'] . '%')
                ->description('Sign-ups per unique visitor'
                    . ($before['conversion'] === null ? '' : " · {$before['conversion']}% before"))
                ->descriptionIcon(Heroicon::Funnel)
                ->icon(Heroicon::OutlinedFunnel)
                ->color('success'),
        ];
    }

    private function trendStat(string $label, int $current, int $previous, int $days): Stat
    {
        [$pct, $direction] = DashboardMetrics::trend($current, $previous);

        $description = match (true) {
            $direction === 'flat' => "Same as the previous {$days} days",
            $pct === null => "Up from 0 in the previous {$days} days",
            default => ($direction === 'up' ? '+' : '−') . "{$pct}% vs previous {$days} days",
        };

        return Stat::make($label, number_format($current))
            ->description($description)
            ->descriptionIcon(match ($direction) {
                'up' => Heroicon::ArrowTrendingUp,
                'down' => Heroicon::ArrowTrendingDown,
                default => Heroicon::Minus,
            });
    }
}
