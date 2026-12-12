<?php

namespace App\Actions\Metrics;

use App\Actions\Dashboard\DashboardCards;
use App\Models\DashboardCard;
use App\Models\MetricReading;
use App\Models\MetricTracker;
use App\Models\User;
use App\Support\DashboardCardConfig;
use App\Support\PeriodRange;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create / change / delete metric trackers and their readings. A tracker lives on Analytics as a
 * "My cards" card (kind metric_tracker, config {tracker_id}); creating a tracker adds its card in the
 * same transaction, deleting it removes its readings and its card(s).
 */
class MetricTrackers
{
    public function __construct(
        private readonly DashboardCards $cards,
        private readonly MetricTrackerData $data,
    ) {}

    /**
     * Every tracker with its readings (newest first, each with the change from the one before), its latest
     * numbers and the id of its card.
     *
     * @return list<array<string, mixed>>
     */
    public function list(User $user): array
    {
        $trackers = $user->metricTrackers()->with(['readings', 'tag'])->get();
        $cardIds = $this->cardIds($user);

        return $trackers->map(fn (MetricTracker $tracker): array => $this->present($user, $tracker, $cardIds))->all();
    }

    /**
     * @param array<string, mixed> $data title, unit, mode, tag_id
     * @return array{tracker: MetricTracker, card: DashboardCard}
     */
    public function create(User $user, array $data, ?string $size = null): array
    {
        return DB::transaction(function () use ($user, $data, $size): array {
            // Lock the user's trackers so two quick adds cannot pass the cap together.
            $count = $user->metricTrackers()->lockForUpdate()->count();

            if ($count >= MetricTracker::MAX_TRACKERS) {
                throw ValidationException::withMessages(['title' => 'At most ' . MetricTracker::MAX_TRACKERS . ' trackers!']);
            }

            $tracker = $user->metricTrackers()->create($this->clean($data));
            $card = $this->cards->addTrackerCard($user, $tracker, $size);

            return ['tracker' => $tracker, 'card' => $card];
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(MetricTracker $tracker, array $data): MetricTracker
    {
        $tracker->update($this->clean($data));

        return $tracker->refresh();
    }

    /** The tracker, its readings and every card showing it. */
    public function delete(User $user, MetricTracker $tracker): void
    {
        DB::transaction(function () use ($user, $tracker): void {
            foreach ($this->cardsFor($user, $tracker) as $card) {
                $card->delete();
            }

            $tracker->readings()->delete();
            $tracker->delete();
        });
    }

    /**
     * @param array<string, mixed> $data value, recorded_at, note
     */
    public function addReading(MetricTracker $tracker, array $data): MetricReading
    {
        $note = trim((string) ($data['note'] ?? ''));

        return $tracker->readings()->create([
            'value' => round((float) $data['value'], 4),
            'recorded_at' => (string) $data['recorded_at'],
            'note' => $note === '' ? null : $note,
        ]);
    }

    public function deleteReading(MetricReading $reading): void
    {
        $reading->delete();
    }

    /**
     * Cards of kind metric_tracker showing this tracker (checked in PHP: the JSON config is portable that way).
     *
     * @return list<DashboardCard>
     */
    public function cardsFor(User $user, MetricTracker $tracker): array
    {
        return $user->dashboardCards()
            ->where('kind', DashboardCardConfig::TRACKER)
            ->get()
            ->filter(fn (DashboardCard $card): bool => (int) ($card->config['tracker_id'] ?? 0) === (int) $tracker->id)
            ->values()
            ->all();
    }

    /**
     * The tracker's cards with their numbers for the range (sent back after a change, so the card updates in place).
     *
     * @return list<array<string, mixed>>
     */
    public function presentCards(User $user, MetricTracker $tracker, PeriodRange $range): array
    {
        return array_map(
            fn (DashboardCard $card): array => $this->cards->present($user, $card, $range),
            $this->cardsFor($user, $tracker),
        );
    }

    /**
     * @param null|array<int, int> $cardIds tracker id => card id
     * @return array<string, mixed>
     */
    public function present(User $user, MetricTracker $tracker, ?array $cardIds = null): array
    {
        $tracker->loadMissing(['readings', 'tag']);
        $cardIds ??= $this->cardIds($user);
        $latest = $this->data->build($user, $tracker);

        return [
            ...MetricTrackerData::summary($tracker),
            'card_id' => $cardIds[(int) $tracker->id] ?? null,
            'readings_count' => $tracker->readings->count(),
            'latest' => array_intersect_key($latest, array_flip(['value', 'date', 'previous', 'change', 'change_pct', 'reading', 'cost'])),
            'readings' => array_reverse(MetricTrackerData::history($tracker->readings)),
            'created_at' => $tracker->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, int> tracker id => card id
     */
    private function cardIds(User $user): array
    {
        $out = [];

        foreach ($user->dashboardCards()->where('kind', DashboardCardConfig::TRACKER)->get() as $card) {
            $out[(int) ($card->config['tracker_id'] ?? 0)] ??= (int) $card->id;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        $out = array_intersect_key($data, array_flip(['title', 'unit', 'mode', 'tag_id']));

        foreach (['title', 'unit'] as $key) {
            if (array_key_exists($key, $out)) {
                $out[$key] = trim(preg_replace('/\s+/u', ' ', (string) $out[$key]) ?? '');
            }
        }

        if (array_key_exists('tag_id', $out)) {
            $out['tag_id'] = $out['tag_id'] === null || $out['tag_id'] === '' ? null : (int) $out['tag_id'];
        }

        return $out;
    }
}
