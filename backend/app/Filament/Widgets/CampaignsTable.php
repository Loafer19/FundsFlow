<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\HasDashboardPeriod;
use App\Support\Admin\CampaignMetrics;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * One row per utm_campaign + utm_content. Rows are aggregated in PHP (a few dozen at most), so the
 * table is fed through records() and sorted here.
 */
class CampaignsTable extends TableWidget
{
    use HasDashboardPeriod;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $days = $this->period();

        return $table
            ->heading('Campaigns')
            ->description("By utm_campaign and utm_content, last {$days} days. “(none)” is a visit without UTM tags.")
            ->records(function (?string $sortColumn, ?string $sortDirection) use ($days): array {
                $rows = CampaignMetrics::rows($days);
                $column = in_array($sortColumn, ['campaign', 'content', 'visits', 'visitors', 'signups', 'conversion', 'first_seen', 'last_seen'], true)
                    ? $sortColumn
                    : 'visits';
                $dir = $sortColumn && $sortDirection === 'asc' ? 1 : -1;

                usort($rows, fn (array $a, array $b): int => $dir * ($a[$column] <=> $b[$column]) ?: $b['visits'] <=> $a['visits']);

                $keyed = [];

                foreach ($rows as $row) {
                    $keyed[$row['campaign'] . '|' . $row['content']] = $row;
                }

                return $keyed;
            })
            ->paginated(false)
            ->emptyStateHeading('No landing visits in this period')
            ->emptyStateDescription('Visits appear once the landing script reports them (POST /api/public/visits).')
            ->emptyStateIcon('heroicon-o-megaphone')
            ->columns([
                TextColumn::make('campaign')->label('Campaign')->weight('medium')->sortable(),
                TextColumn::make('content')->label('Content')->sortable()->color('gray'),
                TextColumn::make('visits')->label('Visits')->numeric()->sortable(),
                TextColumn::make('visitors')->label('Unique visitors')->numeric()->sortable(),
                TextColumn::make('signups')->label('Sign-ups')->numeric()->sortable()->badge()->color(fn (int $state): string => $state > 0 ? 'primary' : 'gray'),
                TextColumn::make('conversion')
                    ->label('Conversion')
                    ->sortable()
                    ->formatStateUsing(fn (?float $state): string => $state === null ? '—' : $state . '%')
                    ->tooltip('Sign-ups per unique visitor'),
                TextColumn::make('first_seen')->label('First seen')->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('last_seen')->label('Last seen')->dateTime('d.m.Y H:i')->sortable(),
            ]);
    }
}
