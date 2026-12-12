<?php

namespace App\Actions\Metrics;

use App\Models\MetricReading;
use App\Models\MetricTracker;
use App\Models\Transaction;
use App\Models\User;
use App\Support\PeriodRange;
use App\Support\TagSplits;
use App\Support\TagTree;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Numbers of a metric tracker card, as of the end of the Analytics date range:
 *
 * - snapshot: the latest value, its change vs the reading before, and the recent values;
 * - meter: what was used between consecutive readings (r[i] − r[i−1]): the latest delta vs the delta
 *   before, the latest raw reading and the recent deltas. With a linked category tag, the cost per
 *   unit = the tag's expenses (sub-tags and split parts included) / units used: over the date range
 *   when readings and expenses both fall in it, otherwise between the last two readings.
 */
class MetricTrackerData
{
    /** Points on the card chart (the most recent ones up to the end of the range). */
    public const MAX_POINTS = 12;

    /**
     * @return array<string, mixed>
     */
    public function build(User $user, MetricTracker $tracker, ?PeriodRange $range = null): array
    {
        $readings = $tracker->relationLoaded('readings') ? $tracker->readings : $tracker->readings()->get();
        $until = $range?->to->toDateString();
        $upTo = $until === null ? $readings : $readings->filter(fn (MetricReading $r): bool => $r->recorded_at->toDateString() <= $until)->values();
        $points = self::points($tracker, $upTo);
        $latest = $points[count($points) - 1] ?? null;
        $before = $points[count($points) - 2] ?? null;
        $lastReading = $upTo->last();
        $inRange = $range === null ? [] : array_values(array_filter(
            $points,
            fn (array $p): bool => $p['date'] >= $range->from->toDateString() && $p['date'] <= $range->to->toDateString(),
        ));

        $out = [
            'label' => $tracker->title,
            'tracker' => self::summary($tracker),
            'period' => $range ? ['from' => $range->from->toDateString(), 'to' => $range->to->toDateString()] : null,
            'readings_count' => $upTo->count(),
            'value' => $latest['value'] ?? null,
            'date' => $latest['date'] ?? null,
            'from' => $latest['from'] ?? null,
            'previous' => $before['value'] ?? null,
            'previous_date' => $before['date'] ?? null,
            'change' => $latest !== null && $before !== null ? round($latest['value'] - $before['value'], 4) : null,
            'change_pct' => $latest !== null && $before !== null && (float) $before['value'] !== 0.0
                ? round(($latest['value'] - $before['value']) / abs($before['value']) * 100, 1)
                : null,
            'reading' => $lastReading ? ['value' => (float) $lastReading->value, 'date' => $lastReading->recorded_at->toDateString()] : null,
            // Meter: units used in the range (sum of the deltas of readings taken in it); snapshot: last value minus the one before the range.
            'period_delta' => $tracker->isMeter()
                ? ($inRange === [] ? null : round(array_sum(array_column($inRange, 'value')), 4))
                : $this->snapshotPeriodChange($points, $range),
            'series' => array_map(
                static fn (array $p): array => array_intersect_key($p, array_flip(['date', 'value'])),
                array_slice($points, -self::MAX_POINTS),
            ),
            'cost' => null,
        ];

        if ($tracker->isMeter() && $tracker->tag_id !== null) {
            $out['cost'] = $this->cost($user, $tracker, $range, $inRange, $latest);
        }

        return $out;
    }

    /**
     * Snapshot values, or meter deltas (each with the reading it ends at and the date it starts from).
     *
     * @param Collection<int, MetricReading> $readings oldest first
     * @return list<array{date: string, value: float, reading?: float, from?: string}>
     */
    public static function points(MetricTracker $tracker, Collection $readings): array
    {
        $readings = $readings->values();

        if (!$tracker->isMeter()) {
            return $readings->map(fn (MetricReading $r): array => [
                'date' => $r->recorded_at->toDateString(),
                'value' => (float) $r->value,
            ])->all();
        }

        $points = [];

        for ($i = 1; $i < $readings->count(); $i++) {
            $points[] = [
                'date' => $readings[$i]->recorded_at->toDateString(),
                'value' => round((float) $readings[$i]->value - (float) $readings[$i - 1]->value, 4),
                'reading' => (float) $readings[$i]->value,
                'from' => $readings[$i - 1]->recorded_at->toDateString(),
            ];
        }

        return $points;
    }

    /**
     * Each reading with the change from the reading before it (oldest first); for the drawer history.
     *
     * @param Collection<int, MetricReading> $readings oldest first
     * @return list<array<string, mixed>>
     */
    public static function history(Collection $readings): array
    {
        $out = [];
        $previous = null;

        foreach ($readings->values() as $reading) {
            $out[] = [
                'id' => (int) $reading->id,
                'value' => (float) $reading->value,
                'recorded_at' => $reading->recorded_at->toDateString(),
                'note' => $reading->note,
                'delta' => $previous === null ? null : round((float) $reading->value - (float) $previous->value, 4),
            ];
            $previous = $reading;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(MetricTracker $tracker): array
    {
        $tag = $tracker->tag_id !== null ? $tracker->tag : null;

        return [
            'id' => (int) $tracker->id,
            'title' => $tracker->title,
            'unit' => $tracker->unit,
            'mode' => $tracker->mode,
            'tag_id' => $tracker->tag_id,
            'tag' => $tag ? ['id' => (int) $tag->id, 'title' => $tag->title, 'emoji' => $tag->emoji, 'archived' => $tag->trashed()] : null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $points
     */
    private function snapshotPeriodChange(array $points, ?PeriodRange $range): ?float
    {
        if ($range === null || $points === []) {
            return null;
        }

        $from = $range->from->toDateString();
        $before = null;
        $last = null;

        foreach ($points as $point) {
            if ($point['date'] < $from) {
                $before = $point;
            } else {
                $last = $point;
            }
        }

        return $before !== null && $last !== null ? round($last['value'] - $before['value'], 4) : null;
    }

    /**
     * @param list<array<string, mixed>> $inRange meter points with their reading in the range
     * @param null|array<string, mixed> $latest the latest meter point
     * @return null|array<string, mixed>
     */
    private function cost(User $user, MetricTracker $tracker, ?PeriodRange $range, array $inRange, ?array $latest): ?array
    {
        $ids = TagTree::for($user)->expand([(int) $tracker->tag_id]);

        if ($ids === []) {
            return null;
        }

        // The date range: what the tag cost in it / units used in it.
        $units = round(array_sum(array_column($inRange, 'value')), 4);

        if ($range !== null && $units > 0) {
            $spent = $this->expenses($user, $ids, $range->from, $range->to);

            if ($spent > 0) {
                return $this->costOut($spent, $units, 'period', $range->from->toDateString(), $range->to->toDateString());
            }
        }

        // Otherwise the last two readings: what the tag cost after the earlier one, up to the later one.
        if ($latest !== null && $latest['value'] > 0) {
            $from = CarbonImmutable::parse($latest['from'])->addDay();
            $to = CarbonImmutable::parse($latest['date']);
            $spent = $from->lte($to) ? $this->expenses($user, $ids, $from, $to) : 0.0;

            if ($spent > 0) {
                return $this->costOut($spent, (float) $latest['value'], 'readings', $from->toDateString(), $to->toDateString());
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function costOut(float $spent, float $units, string $basis, string $from, string $to): array
    {
        return [
            'per_unit' => round($spent / $units, 4),
            'spent' => round($spent, 2),
            'units' => $units,
            'basis' => $basis,
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * Expenses of a tag set (its share of split rows, plus categorised transfer fees), positive.
     *
     * @param list<int> $ids
     */
    private function expenses(User $user, array $ids, CarbonImmutable $from, CarbonImmutable $to): float
    {
        $rows = Transaction::query()
            ->where('user_id', $user->id)
            ->standard()
            ->onDays($from->toDateString(), $to->toDateString())
            ->where('amount', '<', 0)
            ->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $ids))
            ->with('tags:id')
            ->get();

        $transfers = Transaction::query()
            ->where('user_id', $user->id)
            ->transfers()
            ->onDays($from->toDateString(), $to->toDateString())
            ->whereHas('tags', fn ($q) => $q->where('tag_transaction.role', Transaction::LINK_FEE)->whereIn('tags.id', $ids))
            ->with('tags:id')
            ->get();

        $spent = 0.0;

        foreach ($rows->concat(TagSplits::feeRows($transfers)) as $tx) {
            $spent -= min(0.0, TagSplits::share($tx, $ids));
        }

        return round($spent, 2);
    }
}
