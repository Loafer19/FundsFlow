<?php

namespace App\Http\Controllers;

use App\Actions\Dashboard\DashboardCards;
use App\Actions\Metrics\MetricTrackers;
use App\Http\Requests\MetricReadingRequest;
use App\Http\Requests\MetricTrackerRequest;
use App\Models\MetricReading;
use App\Models\MetricTracker;
use App\Support\PeriodRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Readings & snapshots trackers ("My cards" → Metric tracker). Changes send back the tracker and its
 * card(s) computed for from/to (the Analytics date range), so the card updates in place.
 */
class MetricTrackerController extends Controller
{
    public function __construct(
        private readonly MetricTrackers $trackers,
        private readonly DashboardCards $cards,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->trackers->list($request->user()));
    }

    public function store(MetricTrackerRequest $request): JsonResponse
    {
        $user = $request->user();
        $created = $this->trackers->create($user, $request->safe()->except('size'), $request->validated('size'));

        return response()->json([
            'message' => 'Tracker created!',
            'tracker' => $this->trackers->present($user, $created['tracker']),
            'card' => $this->cards->present($user, $created['card'], $this->range($request)),
        ], 201);
    }

    public function update(MetricTrackerRequest $request, int $tracker): JsonResponse
    {
        $user = $request->user();
        $model = $this->trackers->update($this->own($request, $tracker), $request->safe()->except('size'));

        return response()->json([
            'message' => 'Tracker updated!',
            'tracker' => $this->trackers->present($user, $model),
            'cards' => $this->trackers->presentCards($user, $model, $this->range($request)),
        ]);
    }

    public function destroy(Request $request, int $tracker): JsonResponse
    {
        $this->trackers->delete($request->user(), $this->own($request, $tracker));

        return response()->json(['message' => 'Tracker deleted!']);
    }

    public function storeReading(MetricReadingRequest $request, int $tracker): JsonResponse
    {
        $model = $this->own($request, $tracker);
        $reading = $this->trackers->addReading($model, $request->validated());

        return response()->json([
            'message' => 'Reading added!',
            'reading_id' => (int) $reading->id,
            ...$this->fresh($request, $model),
        ], 201);
    }

    public function destroyReading(Request $request, int $tracker, int $reading): JsonResponse
    {
        $model = $this->own($request, $tracker);
        $row = MetricReading::query()->where('tracker_id', $model->id)->findOrFail($reading);
        $this->trackers->deleteReading($row);

        return response()->json([
            'message' => 'Reading deleted!',
            ...$this->fresh($request, $model),
        ]);
    }

    private function own(Request $request, int $id): MetricTracker
    {
        return $request->user()->metricTrackers()->findOrFail($id);
    }

    private function range(Request $request): PeriodRange
    {
        return PeriodRange::resolve($request->user(), $request->only(['from', 'to', 'period']));
    }

    /**
     * @return array{tracker: array<string, mixed>, cards: list<array<string, mixed>>}
     */
    private function fresh(Request $request, MetricTracker $tracker): array
    {
        $tracker = $tracker->fresh(['readings', 'tag']) ?? $tracker;

        return [
            'tracker' => $this->trackers->present($request->user(), $tracker),
            'cards' => $this->trackers->presentCards($request->user(), $tracker, $this->range($request)),
        ];
    }
}
