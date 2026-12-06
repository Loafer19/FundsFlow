<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\HasDashboardPeriod;
use App\Support\Admin\CampaignMetrics;
use App\Support\Admin\DashboardCharts;
use Filament\Widgets\ChartWidget;

class CampaignsChart extends ChartWidget
{
    use HasDashboardPeriod;

    protected static bool $isDiscovered = false;

    protected ?string $maxHeight = '260px';

    protected int|string|array $columnSpan = 'full';

    public function getHeading(): string
    {
        return 'Visits vs sign-ups per day';
    }

    public function getDescription(): string
    {
        return "Landing visits and accounts created through them, last {$this->period()} days";
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $perDay = CampaignMetrics::perDay($this->period());
        $points = $this->period() > 30 ? 0 : 2;

        return [
            'datasets' => [
                [
                    'label' => 'Visits',
                    'data' => array_values($perDay['visits']),
                    'borderColor' => '#3b82f6',
                    'backgroundColor' => 'rgba(59, 130, 246, 0.12)',
                    'pointBackgroundColor' => '#3b82f6',
                    'pointRadius' => $points,
                    'fill' => true,
                    'tension' => 0.35,
                ],
                [
                    'label' => 'Sign-ups',
                    'data' => array_values($perDay['signups']),
                    'borderColor' => '#f59e0b',
                    'backgroundColor' => 'rgba(245, 158, 11, 0.15)',
                    'pointBackgroundColor' => '#f59e0b',
                    'pointRadius' => $points,
                    'fill' => true,
                    'tension' => 0.35,
                ],
            ],
            'labels' => DashboardCharts::labels(array_keys($perDay['visits'])),
        ];
    }

    protected function getOptions(): array
    {
        return DashboardCharts::axisOptions();
    }
}
