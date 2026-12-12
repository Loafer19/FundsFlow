<?php

namespace App\Actions\Dashboard;

use App\Models\DashboardCard;
use App\Models\MetricTracker;
use App\Models\User;
use App\Support\DashboardCardConfig;
use App\Support\PeriodRange;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create / change / delete / reorder "My cards" and present them with their numbers.
 * The single entry point for the web API, the assistant tools and MCP (through the API).
 *
 * "My cards" hold the user's own stat / chart / pie cards and the built-in Analytics widgets
 * (DashboardCardConfig::BUILTINS). Until the user changes the built-in layout, the built-ins are not
 * stored: list() shows them in the default places around the custom cards. The first change that
 * touches a built-in (hide, move, resize, add) writes the default layout as rows ("materialize") and
 * sets users.preferences.analyticsCardsCustomized; reset() goes back to the defaults.
 */
class DashboardCards
{
    public const CUSTOMIZED = 'analyticsCardsCustomized';

    /** Default built-ins shown before the custom cards; the rest come after them. */
    private const LEADING = ['forecast', 'insights', 'top_spending_tags', 'recurring', 'largest_expenses'];

    public function __construct(private readonly DashboardCardData $data) {}

    public function customized(User $user): bool
    {
        return (bool) (($user->preferences ?? [])[self::CUSTOMIZED] ?? false);
    }

    /**
     * @param array<string, mixed> $args from/to (YYYY-MM-DD) or period preset; default this month
     * @return list<array<string, mixed>>
     */
    public function list(User $user, array $args = [], bool $withData = true): array
    {
        $range = $withData ? PeriodRange::resolve($user, $args) : null;
        $cards = $user->dashboardCards()->get()
            ->map(fn (DashboardCard $card): array => $this->present($user, $card, $range))
            ->all();

        return $this->customized($user) ? $cards : $this->withDefaults($cards);
    }

    /**
     * @param array<string, mixed> $input kind, size, config (or the config keys at the top level)
     */
    public function create(User $user, array $input): DashboardCard
    {
        $kind = DashboardCardConfig::anyKind($input['kind'] ?? null);

        if (DashboardCardConfig::isBuiltin($kind)) {
            return $this->addBuiltin($user, $kind, $input['size'] ?? null);
        }

        if (DashboardCardConfig::isTracker($kind)) {
            $trackerId = (int) (($input['config'] ?? [])['tracker_id'] ?? $input['tracker_id'] ?? 0);
            $tracker = $user->metricTrackers()->find($trackerId);

            if (!$tracker) {
                throw ValidationException::withMessages(['tracker_id' => 'Unknown tracker!']);
            }

            return $this->addTrackerCard($user, $tracker, $input['size'] ?? null);
        }

        $config = DashboardCardConfig::normalize($user, $kind, $this->configInput($input));
        $size = DashboardCardConfig::size($input['size'] ?? null, $kind);

        return DB::transaction(function () use ($user, $kind, $config, $size): DashboardCard {
            // Lock the user's cards so two quick adds don't share a position or pass the cap together.
            $cards = $user->dashboardCards()->lockForUpdate()->get(['id', 'kind', 'position']);
            $count = $cards->whereIn('kind', DashboardCardConfig::KINDS)->count();

            if ($count >= DashboardCardConfig::MAX_CARDS) {
                throw ValidationException::withMessages(['kind' => 'At most ' . DashboardCardConfig::MAX_CARDS . ' cards!']);
            }

            return $user->dashboardCards()->create([
                'kind' => $kind,
                'config' => $config,
                'size' => $size,
                'position' => $cards->isEmpty() ? 0 : (int) $cards->max('position') + 1,
            ]);
        });
    }

    /**
     * The card of a metric tracker, at the end (one card per tracker).
     */
    public function addTrackerCard(User $user, MetricTracker $tracker, mixed $size = null): DashboardCard
    {
        $size = DashboardCardConfig::size($size, DashboardCardConfig::TRACKER);

        return DB::transaction(function () use ($user, $tracker, $size): DashboardCard {
            $cards = $user->dashboardCards()->lockForUpdate()->get(['id', 'kind', 'config', 'position']);
            $taken = $cards->contains(fn (DashboardCard $c): bool => DashboardCardConfig::isTracker($c->kind)
                && (int) ($c->config['tracker_id'] ?? 0) === (int) $tracker->id);

            if ($taken) {
                throw ValidationException::withMessages(['tracker_id' => $tracker->title . ' is already on Analytics!']);
            }

            return $user->dashboardCards()->create([
                'kind' => DashboardCardConfig::TRACKER,
                'config' => ['tracker_id' => (int) $tracker->id],
                'size' => $size,
                'position' => $cards->isEmpty() ? 0 : (int) $cards->max('position') + 1,
            ]);
        });
    }

    /**
     * A card by id, or a built-in by its kind (writes the default layout first, so the built-in has a row).
     */
    public function find(User $user, string|int $ref): DashboardCard
    {
        $ref = (string) $ref;

        if (ctype_digit($ref)) {
            return DashboardCard::query()->where('user_id', $user->id)->findOrFail((int) $ref);
        }

        if (!DashboardCardConfig::isBuiltin($ref)) {
            throw (new ModelNotFoundException)->setModel(DashboardCard::class, [$ref]);
        }

        $this->materialize($user);

        return DashboardCard::query()->where('user_id', $user->id)->where('kind', $ref)->firstOrFail();
    }

    /**
     * Kind and config are replaced together; size alone can change too (the ⋮ menu). A built-in
     * only changes its size.
     *
     * @param array<string, mixed> $input
     */
    public function update(User $user, DashboardCard $card, array $input): DashboardCard
    {
        if (DashboardCardConfig::isBuiltin($card->kind)) {
            if (array_key_exists('kind', $input) && strtolower(trim((string) $input['kind'])) !== $card->kind) {
                throw ValidationException::withMessages(['kind' => 'A built-in card cannot change its kind!']);
            }

            if (array_key_exists('size', $input)) {
                $card->size = DashboardCardConfig::size($input['size'], $card->kind);
                $card->save();
            }

            return $card;
        }

        // A tracker card only changes its size (the tracker itself: PATCH /metric-trackers/{id}).
        if (DashboardCardConfig::isTracker($card->kind)) {
            if (array_key_exists('kind', $input) && strtolower(trim((string) $input['kind'])) !== $card->kind) {
                throw ValidationException::withMessages(['kind' => 'A tracker card cannot change its kind!']);
            }

            if (array_key_exists('size', $input)) {
                $card->size = DashboardCardConfig::size($input['size'], $card->kind);
                $card->save();
            }

            return $card;
        }

        $kind = array_key_exists('kind', $input) ? DashboardCardConfig::kind($input['kind']) : $card->kind;
        $configInput = $this->configInput($input);

        if ($configInput !== [] || $kind !== $card->kind) {
            $card->kind = $kind;
            $card->config = DashboardCardConfig::normalize($user, $kind, $configInput !== [] ? $configInput : $card->config);
        }

        if (array_key_exists('size', $input)) {
            $card->size = DashboardCardConfig::size($input['size'], $kind);
        }

        $card->save();

        return $card;
    }

    /**
     * Removing a tracker's card deletes the tracker and its readings too (the card is its only place).
     */
    public function delete(DashboardCard $card): void
    {
        if (DashboardCardConfig::isBuiltin($card->kind)) {
            $this->materialize($card->user);
        }

        if (DashboardCardConfig::isTracker($card->kind)) {
            DB::transaction(function () use ($card): void {
                $tracker = MetricTracker::query()->where('user_id', $card->user_id)->find((int) ($card->config['tracker_id'] ?? 0));
                $card->delete();

                if ($tracker) {
                    $tracker->readings()->delete();
                    $tracker->delete();
                }
            });

            return;
        }

        $card->delete();
    }

    /**
     * New order from a list of the user's card ids (built-ins may be given by kind); positions become
     * 0..n-1. Cards not listed keep their relative order after the listed ones.
     *
     * @param list<int|string> $ids
     */
    public function reorder(User $user, array $ids): void
    {
        $refs = array_values(array_unique(array_map(static fn ($id): string => strtolower(trim((string) $id)), $ids)));
        $bad = array_filter($refs, static fn (string $ref): bool => !ctype_digit($ref) && !DashboardCardConfig::isBuiltin($ref));

        if ($bad !== []) {
            throw ValidationException::withMessages(['ids' => 'Unknown card ids: ' . implode(', ', $bad) . '!']);
        }

        // Moving cards changes where the built-ins sit, so the default layout becomes rows first.
        $this->materialize($user);

        DB::transaction(function () use ($user, $refs): void {
            $cards = $user->dashboardCards()->lockForUpdate()->get();
            $byKind = $cards->filter(fn (DashboardCard $c): bool => DashboardCardConfig::isBuiltin($c->kind))
                ->mapWithKeys(fn (DashboardCard $c): array => [$c->kind => (int) $c->id]);
            $known = $cards->pluck('id')->map(fn ($id) => (int) $id)->all();
            $ids = [];
            $unknown = [];

            foreach ($refs as $ref) {
                $id = ctype_digit($ref) ? (int) $ref : ($byKind[$ref] ?? null);

                if ($id === null || !in_array($id, $known, true)) {
                    $unknown[] = $ref;

                    continue;
                }

                $ids[] = $id;
            }

            if ($unknown !== []) {
                throw ValidationException::withMessages(['ids' => 'Unknown card ids: ' . implode(', ', $unknown) . '!']);
            }

            $ids = array_values(array_unique($ids));
            $this->renumber([...$ids, ...array_values(array_diff($known, $ids))]);
        });
    }

    /**
     * Back to the default built-ins (all of them, default sizes and places); custom cards stay.
     */
    public function reset(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $user->dashboardCards()->whereIn('kind', DashboardCardConfig::BUILTINS)->delete();
            $this->renumber($user->dashboardCards()->pluck('id')->map(fn ($id) => (int) $id)->all());

            $preferences = $fresh->preferences ?? [];
            unset($preferences[self::CUSTOMIZED]);
            $fresh->forceFill(['preferences' => $preferences])->save();
            $user->setAttribute('preferences', $preferences);
        });
    }

    /**
     * Data for an unsaved config (editor live preview).
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function preview(User $user, array $input, array $args): array
    {
        $kind = DashboardCardConfig::kind($input['kind'] ?? null);
        $config = DashboardCardConfig::normalize($user, $kind, $this->configInput($input));

        return [
            'kind' => $kind,
            'size' => DashboardCardConfig::size($input['size'] ?? null, $kind),
            'config' => $config,
            'data' => $this->data->build($user, $kind, $config, PeriodRange::resolve($user, $args)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(User $user, DashboardCard $card, ?PeriodRange $range = null): array
    {
        $builtin = DashboardCardConfig::isBuiltin($card->kind);
        $out = [
            'id' => (int) $card->id,
            // Stable handle for the app: a built-in keeps its kind before and after it gets a row.
            'key' => $builtin ? $card->kind : (string) $card->id,
            'kind' => $card->kind,
            'builtin' => $builtin,
            'size' => $card->size,
            'position' => (int) $card->position,
            'config' => $builtin ? (object) [] : $card->config,
            'label' => DashboardCardConfig::label($user, $card->kind, $builtin ? [] : $card->config),
        ];

        if ($range && !$builtin) {
            $out['data'] = $this->data->build($user, $card->kind, $card->config, $range);
        }

        return $out;
    }

    /**
     * Writes the default built-ins as rows around the custom cards (once per user).
     */
    private function materialize(User $user): void
    {
        if ($this->customized($user)) {
            return;
        }

        DB::transaction(function () use ($user): void {
            // Lock the user row: two first changes at once must not write the defaults twice.
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($this->customized($fresh)) {
                $user->setAttribute('preferences', $fresh->preferences);

                return;
            }

            $cards = $user->dashboardCards()->lockForUpdate()->get();
            $present = $cards->pluck('kind')->all();
            $make = fn (string $kind): ?int => in_array($kind, $present, true) ? null : (int) $user->dashboardCards()->create([
                'kind' => $kind,
                'config' => [],
                'size' => DashboardCardConfig::BUILTIN_SIZES[$kind],
                'position' => 0,
            ])->id;

            $leading = array_values(array_filter(array_map($make, self::LEADING)));
            $trailing = array_values(array_filter(array_map($make, array_diff(DashboardCardConfig::BUILTINS, self::LEADING))));
            $this->renumber([...$leading, ...$cards->pluck('id')->map(fn ($id) => (int) $id)->all(), ...$trailing]);

            $preferences = array_merge($fresh->preferences ?? [], [self::CUSTOMIZED => true]);
            $fresh->forceFill(['preferences' => $preferences])->save();
            $user->setAttribute('preferences', $preferences);
        });
    }

    private function addBuiltin(User $user, string $kind, mixed $size): DashboardCard
    {
        $size = DashboardCardConfig::size($size, $kind);
        $this->materialize($user);

        return DB::transaction(function () use ($user, $kind, $size): DashboardCard {
            $cards = $user->dashboardCards()->lockForUpdate()->get(['id', 'kind', 'position']);

            if ($cards->contains('kind', $kind)) {
                throw ValidationException::withMessages(['kind' => DashboardCardConfig::BUILTIN_LABELS[$kind] . ' is already on Analytics!']);
            }

            return $user->dashboardCards()->create([
                'kind' => $kind,
                'config' => [],
                'size' => $size,
                'position' => $cards->isEmpty() ? 0 : (int) $cards->max('position') + 1,
            ]);
        });
    }

    /**
     * The default built-ins (not stored yet) around the stored cards, positions 0..n-1.
     *
     * @param list<array<string, mixed>> $cards
     * @return list<array<string, mixed>>
     */
    private function withDefaults(array $cards): array
    {
        $present = array_column($cards, 'kind');
        $virtual = fn (string $kind): array => [
            'id' => null,
            'key' => $kind,
            'kind' => $kind,
            'builtin' => true,
            'size' => DashboardCardConfig::BUILTIN_SIZES[$kind],
            'position' => 0,
            'config' => (object) [],
            'label' => DashboardCardConfig::BUILTIN_LABELS[$kind],
        ];
        $pick = fn (array $kinds): array => array_map($virtual, array_values(array_diff($kinds, $present)));
        $all = [
            ...$pick(self::LEADING),
            ...$cards,
            ...$pick(array_values(array_diff(DashboardCardConfig::BUILTINS, self::LEADING))),
        ];

        foreach ($all as $position => &$card) {
            $card['position'] = $position;
        }

        return $all;
    }

    /**
     * @param list<int> $order card ids in their new order
     */
    private function renumber(array $order): void
    {
        foreach ($order as $position => $id) {
            DashboardCard::query()->whereKey($id)->where('position', '!=', $position)->update(['position' => $position]);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function configInput(array $input): array
    {
        if (is_array($input['config'] ?? null)) {
            return $input['config'];
        }

        return array_intersect_key($input, array_flip([
            'title', 'type', 'type_id', 'tags', 'tag_ids', 'filters', 'flow', 'metric', 'agg', 'split', 'split_by', 'chart',
        ]));
    }
}
