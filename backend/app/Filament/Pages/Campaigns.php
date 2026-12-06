<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\CampaignsChart;
use App\Filament\Widgets\CampaignsStats;
use App\Filament\Widgets\CampaignsTable;
use Filament\Support\Icons\Heroicon;

/**
 * /admin/campaigns: landing visits against sign-ups per UTM campaign. Same 7 / 30 / 90 day
 * switch as the dashboard (the widgets read it through InteractsWithPageFilters).
 */
class Campaigns extends Dashboard
{
    protected static string $routePath = 'campaigns';

    protected static ?string $title = 'Campaigns';

    protected static ?string $navigationLabel = 'Campaigns';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = -1;

    /**
     * @return array<class-string>
     */
    public function getWidgets(): array
    {
        return [CampaignsStats::class, CampaignsChart::class, CampaignsTable::class];
    }

    /**
     * @return array<string, ?int>|int
     */
    public function getColumns(): int|array
    {
        return 1;
    }
}
