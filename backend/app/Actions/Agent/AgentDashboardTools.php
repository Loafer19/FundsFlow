<?php

namespace App\Actions\Agent;

use App\Actions\Dashboard\DashboardCards;
use App\Models\DashboardCard;
use App\Models\User;
use App\Support\DashboardCardConfig;
use App\Support\PeriodRange;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Analytics "My cards" for every agent transport (wired in through AgentPlanningTools):
 * list them with their numbers, and Confirm/Cancel proposals to add or remove one.
 * Configs go through DashboardCardConfig, the same validator as the web API.
 */
class AgentDashboardTools
{
    public const READ_TOOLS = ['list_dashboard_cards', 'preview_dashboard_card'];

    public const STAGING_TOOLS = ['add_dashboard_card', 'update_dashboard_card', 'reorder_dashboard_cards', 'remove_dashboard_card'];

    public const PROMPT_RULE = '- Analytics "My cards" (the user\'s own cards on the Analytics tab): list_dashboard_cards shows them with ids and current numbers. add_dashboard_card proposes one (stages Confirm): kind stat (one number: agg of amount or a number field, or metric=fields for every number field of the type, compared with the previous period), chart (metric over time, line or bar, optional split by tag or a field → up to 6 series, e.g. average price_per_liter split by station) or pie (share by tag or a field value). Filters: type (name), tags (titles), filters {field: value} like {station: "WOG"} (needs type). agg sum|avg|count|min|max; flow expense (default for amount)|income|all; size S|M|L. The period always follows the Analytics date picker. update_dashboard_card changes a card (kind, title, filters, metric, agg, flow, split, chart, size; built-in widgets and tracker cards only change size). reorder_dashboard_cards sets the order from a list of ids (built-ins by kind). remove_dashboard_card removes one by id, or hides a built-in widget by kind (forecast, insights, top_spending_tags, recurring, largest_expenses, account_balances). add_dashboard_card can also bring back a hidden built-in (kind = its kind) or add a metric tracker card (kind metric_tracker, tracker_id). preview_dashboard_card computes the numbers of a card config without saving it. Each change stages Confirm.';

    public function __construct(private readonly DashboardCards $cards) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $fn = AgentToolExecutor::fn(...);

        return [
            $fn('list_dashboard_cards', 'List the user\'s Analytics "My cards" in order with id, kind, size, config and current numbers for a period (default this_month; or from/to YYYY-MM-DD).', [
                'type' => 'object',
                'properties' => [
                    'period' => ['type' => 'string', 'enum' => PeriodRange::PRESETS],
                    'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                ],
            ]),
            $fn('add_dashboard_card', 'Propose adding a card to Analytics → My cards. kind may also be metric_tracker (with tracker_id) or a hidden built-in kind to bring it back. Stages Confirm/Cancel; nothing is saved until the user confirms. Examples: fuel spend at WOG = {kind: stat, type: "Fuel", filters: {station: "WOG"}}; price per liter by station = {kind: chart, type: "Fuel", metric: "price_per_liter", agg: "avg", split: "station", chart: "line"}; spending by tag = {kind: pie, split: "tag"}.', [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => [...DashboardCardConfig::KINDS, DashboardCardConfig::TRACKER, ...DashboardCardConfig::BUILTINS]],
                    'tracker_id' => ['type' => 'integer', 'description' => 'metric_tracker only: tracker id from list_metric_trackers'],
                    'title' => ['type' => 'string', 'description' => 'Optional own title (default: automatic)'],
                    'type' => ['type' => 'string', 'description' => 'Transaction type name (needed for field metrics, field filters and field split)'],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tag titles to filter by (child tags included)'],
                    'filters' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'number', 'boolean']], 'description' => 'Field key = value, e.g. {"station": "WOG"}'],
                    'metric' => ['type' => 'string', 'description' => 'amount (default), a number field key of the type (e.g. price_per_liter, liters), or fields (stat only: all number fields)'],
                    'agg' => ['type' => 'string', 'enum' => DashboardCardConfig::AGGS],
                    'flow' => ['type' => 'string', 'enum' => DashboardCardConfig::FLOWS, 'description' => 'Which transactions: expense (default for amount), income, all (default for fields)'],
                    'split' => ['type' => 'string', 'description' => 'chart/pie: tag, or a field key of the type (e.g. station). Required for pie.'],
                    'chart' => ['type' => 'string', 'enum' => DashboardCardConfig::CHARTS],
                    'size' => ['type' => 'string', 'enum' => DashboardCardConfig::SIZES, 'description' => 'S = quarter, M = half, L = full width. Default: stat S, chart/pie M.'],
                ],
                'required' => ['kind'],
            ]),
            $fn('update_dashboard_card', 'Propose editing one of My cards by id (built-ins by kind). Stages Confirm/Cancel. Omitted fields keep their value; built-in widgets and tracker cards only change size.', [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => ['integer', 'string'], 'description' => 'Card id, or a built-in kind'],
                    'kind' => ['type' => 'string', 'enum' => DashboardCardConfig::KINDS],
                    'title' => ['type' => 'string', 'description' => 'Optional own title (default: automatic)'],
                    'type' => ['type' => 'string', 'description' => 'Transaction type name (needed for field metrics, field filters and field split)'],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tag titles to filter by (child tags included)'],
                    'filters' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'number', 'boolean']], 'description' => 'Field key = value, e.g. {"station": "WOG"}'],
                    'metric' => ['type' => 'string', 'description' => 'amount (default), a number field key of the type (e.g. price_per_liter, liters), or fields (stat only: all number fields)'],
                    'agg' => ['type' => 'string', 'enum' => DashboardCardConfig::AGGS],
                    'flow' => ['type' => 'string', 'enum' => DashboardCardConfig::FLOWS, 'description' => 'Which transactions: expense (default for amount), income, all (default for fields)'],
                    'split' => ['type' => 'string', 'description' => 'chart/pie: tag, or a field key of the type (e.g. station). Required for pie.'],
                    'chart' => ['type' => 'string', 'enum' => DashboardCardConfig::CHARTS],
                    'size' => ['type' => 'string', 'enum' => DashboardCardConfig::SIZES, 'description' => 'S = quarter, M = half, L = full width. Default: stat S, chart/pie M.'],
                ],
                'required' => ['id'],
            ]),
            $fn('reorder_dashboard_cards', 'Propose a new order for Analytics → My cards. Stages Confirm/Cancel. Cards not listed keep their relative order after the listed ones.', [
                'type' => 'object',
                'properties' => ['ids' => ['type' => 'array', 'items' => ['type' => ['integer', 'string']], 'description' => 'Card ids in the wanted order (built-ins by kind)']],
                'required' => ['ids'],
            ]),
            $fn('preview_dashboard_card', 'Compute the numbers of a card config for a period without saving it (to check a card before proposing it).', [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => DashboardCardConfig::KINDS],
                    'title' => ['type' => 'string', 'description' => 'Optional own title (default: automatic)'],
                    'type' => ['type' => 'string', 'description' => 'Transaction type name (needed for field metrics, field filters and field split)'],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Tag titles to filter by (child tags included)'],
                    'filters' => ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'number', 'boolean']], 'description' => 'Field key = value, e.g. {"station": "WOG"}'],
                    'metric' => ['type' => 'string', 'description' => 'amount (default), a number field key of the type (e.g. price_per_liter, liters), or fields (stat only: all number fields)'],
                    'agg' => ['type' => 'string', 'enum' => DashboardCardConfig::AGGS],
                    'flow' => ['type' => 'string', 'enum' => DashboardCardConfig::FLOWS, 'description' => 'Which transactions: expense (default for amount), income, all (default for fields)'],
                    'split' => ['type' => 'string', 'description' => 'chart/pie: tag, or a field key of the type (e.g. station). Required for pie.'],
                    'chart' => ['type' => 'string', 'enum' => DashboardCardConfig::CHARTS],
                    'size' => ['type' => 'string', 'enum' => DashboardCardConfig::SIZES, 'description' => 'S = quarter, M = half, L = full width. Default: stat S, chart/pie M.'],
                    'period' => ['type' => 'string', 'enum' => PeriodRange::PRESETS],
                    'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                ],
                'required' => ['kind'],
            ]),
            $fn('remove_dashboard_card', 'Propose removing one of My cards by id from list_dashboard_cards, or hiding a built-in widget by kind (forecast, insights, top_spending_tags, recurring, largest_expenses, account_balances). Removing a tracker card also deletes that tracker and its readings. Stages Confirm/Cancel.', [
                'type' => 'object',
                'properties' => ['id' => ['type' => ['integer', 'string'], 'description' => 'Card id, or a built-in kind']],
                'required' => ['id'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function read(User $user, array $args, string $name = 'list_dashboard_cards'): array
    {
        if ($name === 'preview_dashboard_card') {
            try {
                $card = $this->cards->preview($user, $args, $args);
            } catch (ValidationException $e) {
                throw new InvalidArgumentException((string) collect($e->errors())->flatten()->first());
            }

            return [
                'preview' => true,
                'period' => PeriodRange::resolve($user, $args)->toArray(),
                'card' => $this->compact([...$card, 'id' => null, 'label' => DashboardCardConfig::label($user, $card['kind'], $card['config'])]),
                'note' => 'Nothing was saved. Use add_dashboard_card to propose this card.',
            ];
        }

        $cards = array_map(fn (array $card): array => $this->compact($card), $this->cards->list($user, $args));

        return ['count' => count($cards), 'period' => PeriodRange::resolve($user, $args)->toArray(), 'cards' => $cards];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    public function prepare(User $user, string $name, array $args): array
    {
        return match ($name) {
            'add_dashboard_card' => $this->prepareAdd($user, $args),
            'remove_dashboard_card' => $this->prepareRemove($user, $args),
            'update_dashboard_card' => $this->prepareUpdate($user, $args),
            'reorder_dashboard_cards' => $this->prepareReorder($user, $args),
            default => throw new InvalidArgumentException("Unknown staging tool: {$name}"),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, message: string, summary: string}
     */
    public function apply(User $user, string $action, array $payload): array
    {
        try {
            if ($action === 'update_dashboard_card') {
                $card = $this->findCard($user, $payload['id'] ?? null);

                if (!$card) {
                    return ['ok' => false, 'message' => 'That card no longer exists.', 'summary' => 'Dashboard card to update no longer exists.'];
                }
                $card = $this->cards->update($user, $card, is_array($payload['input'] ?? null) ? $payload['input'] : []);
                $label = $this->label($user, $card);

                return ['ok' => true, 'message' => '✅ Card updated: ' . $label, 'summary' => 'Dashboard card updated via agent confirm: ' . $label];
            }

            if ($action === 'reorder_dashboard_cards') {
                $this->cards->reorder($user, is_array($payload['ids'] ?? null) ? $payload['ids'] : []);

                return ['ok' => true, 'message' => '✅ Cards reordered.', 'summary' => 'Dashboard cards reordered via agent confirm.'];
            }

            if ($action === 'remove_dashboard_card' && isset($payload['kind'])) {
                $card = $this->findCard($user, $payload['kind']);

                if (!$card) {
                    return ['ok' => false, 'message' => 'That widget is already hidden.', 'summary' => 'Built-in widget already hidden.'];
                }
                $label = $this->label($user, $card);
                $this->cards->delete($card);

                return ['ok' => true, 'message' => '✅ Widget hidden: ' . $label, 'summary' => 'Built-in widget hidden via agent confirm: ' . $label];
            }

            if ($action === 'add_dashboard_card') {
                $card = $this->cards->create($user, $payload);
                $label = DashboardCardConfig::label($user, $card->kind, $card->config);

                return ['ok' => true, 'message' => '✅ Card added to Analytics → My cards: ' . $label, 'summary' => 'Dashboard card added via agent confirm: ' . $label];
            }

            if ($action === 'remove_dashboard_card') {
                $card = $user->dashboardCards()->find((int) ($payload['id'] ?? 0));

                if (!$card) {
                    return ['ok' => false, 'message' => 'That card no longer exists.', 'summary' => 'Dashboard card to remove no longer exists.'];
                }

                $label = DashboardCardConfig::label($user, $card->kind, $card->config);
                $this->cards->delete($card);

                return ['ok' => true, 'message' => '✅ Card removed: ' . $label, 'summary' => 'Dashboard card removed via agent confirm: ' . $label];
            }
        } catch (ValidationException $e) {
            return ['ok' => false, 'message' => 'Not saved: ' . $e->getMessage(), 'summary' => 'Dashboard card change failed: ' . $e->getMessage()];
        }

        return ['ok' => false, 'message' => 'Nothing to confirm.', 'summary' => 'Nothing to confirm.'];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareAdd(User $user, array $args): array
    {
        $raw = strtolower(trim((string) ($args['kind'] ?? '')));

        if (DashboardCardConfig::isBuiltin($raw)) {
            $visible = collect($this->cards->list($user, [], false))->contains(fn (array $c): bool => ($c['kind'] ?? null) === $raw);

            if ($visible) {
                throw new InvalidArgumentException('That built-in widget is already on Analytics.');
            }
            $label = DashboardCardConfig::BUILTIN_LABELS[$raw] ?? $raw;

            return ['payload' => ['kind' => $raw, 'size' => $args['size'] ?? null], 'preview' => 'Show the built-in widget “' . $label . '” on Analytics again.'];
        }

        if ($raw === DashboardCardConfig::TRACKER) {
            $tracker = is_numeric($args['tracker_id'] ?? null) ? $user->metricTrackers()->find((int) $args['tracker_id']) : null;

            if (!$tracker) {
                throw new InvalidArgumentException('tracker_id: unknown tracker; call list_metric_trackers first.');
            }

            return ['payload' => ['kind' => $raw, 'tracker_id' => (int) $tracker->id, 'size' => $args['size'] ?? null], 'preview' => 'Add the metric tracker card “' . $tracker->title . '” to Analytics → My cards.'];
        }

        $kind = DashboardCardConfig::kind($args['kind'] ?? null);
        $config = DashboardCardConfig::normalize($user, $kind, $args);
        $size = DashboardCardConfig::size($args['size'] ?? null, $kind);

        if ($user->dashboardCards()->whereIn('kind', DashboardCardConfig::KINDS)->count() >= DashboardCardConfig::MAX_CARDS) {
            throw new InvalidArgumentException('At most ' . DashboardCardConfig::MAX_CARDS . ' cards; remove one first.');
        }

        $label = DashboardCardConfig::label($user, $kind, $config);
        $preview = 'Add to Analytics → My cards: ' . ucfirst($kind) . ' “' . $label . '” (size ' . $size . ').'
            . "\nIt follows the Analytics date range.";

        return ['payload' => ['kind' => $kind, 'size' => $size, 'config' => $config], 'preview' => $preview];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function findCard(User $user, mixed $ref): ?DashboardCard
    {
        if (!is_scalar($ref) || trim((string) $ref) === '') {
            return null;
        }

        try {
            return $this->cards->find($user, is_numeric($ref) ? (int) $ref : strtolower(trim((string) $ref)));
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    private function label(User $user, DashboardCard $card): string
    {
        if (DashboardCardConfig::isBuiltin($card->kind)) {
            return (string) (DashboardCardConfig::BUILTIN_LABELS[$card->kind] ?? $card->kind);
        }

        if (DashboardCardConfig::isTracker($card->kind)) {
            return (string) ($user->metricTrackers()->find((int) ($card->config['tracker_id'] ?? 0))?->title ?? 'Metric tracker');
        }

        return DashboardCardConfig::label($user, $card->kind, $card->config);
    }

    /**
     * Config keys the agent may pass at the top level (same names as add_dashboard_card).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function cardInput(array $args): array
    {
        return array_filter(
            array_intersect_key($args, array_flip(['kind', 'title', 'type', 'tags', 'filters', 'metric', 'agg', 'flow', 'split', 'chart', 'size', 'config'])),
            static fn ($v): bool => $v !== null,
        );
    }

    private function ref(DashboardCard $card): int|string
    {
        return DashboardCardConfig::isBuiltin($card->kind) ? $card->kind : (int) $card->id;
    }

    private function prepareUpdate(User $user, array $args): array
    {
        $card = $this->findCard($user, $args['id'] ?? null);

        if (!$card) {
            throw new InvalidArgumentException('Unknown card id; call list_dashboard_cards first.');
        }

        $input = $this->cardInput($args);

        if ($input === []) {
            throw new InvalidArgumentException('nothing to change: pass at least one field');
        }

        $before = $this->label($user, $card);
        $lines = ['Update card “' . $before . '”:'];

        foreach ($input as $key => $value) {
            $lines[] = ucfirst($key) . ': ' . (is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) $value);
        }

        return ['payload' => ['id' => $this->ref($card), 'input' => $input], 'preview' => implode("\n", $lines)];
    }

    private function prepareReorder(User $user, array $args): array
    {
        $ids = is_array($args['ids'] ?? null) ? array_values(array_filter($args['ids'], 'is_scalar')) : [];

        if ($ids === []) {
            throw new InvalidArgumentException('ids must list card ids (or built-in kinds) in the wanted order');
        }

        $listed = collect($this->cards->list($user, [], false));
        $labels = [];

        foreach ($ids as $id) {
            $ref = strtolower(trim((string) $id));
            $card = $listed->first(fn (array $c): bool => (string) ($c['id'] ?? '') === $ref || (string) ($c['kind'] ?? '') === $ref);

            if (!$card) {
                throw new InvalidArgumentException("Unknown card id: {$ref}; call list_dashboard_cards first.");
            }
            $labels[] = (string) ($card['label'] ?? $ref);
        }

        return ['payload' => ['ids' => array_map('strval', $ids)], 'preview' => "Reorder Analytics → My cards:\n" . implode("\n", array_map(fn (int $i, string $l): string => ($i + 1) . '. ' . $l, array_keys($labels), $labels))];
    }

    private function prepareRemove(User $user, array $args): array
    {
        $ref = $args['id'] ?? null;

        if (is_string($ref) && DashboardCardConfig::isBuiltin(strtolower(trim($ref)))) {
            $kind = strtolower(trim($ref));
            $visible = collect($this->cards->list($user, [], false))->contains(fn (array $c): bool => ($c['kind'] ?? null) === $kind && ($c['builtin'] ?? false));

            if (!$visible) {
                throw new InvalidArgumentException('That built-in widget is already hidden.');
            }

            return ['payload' => ['kind' => $kind], 'preview' => 'Hide the built-in widget “' . (DashboardCardConfig::BUILTIN_LABELS[$kind] ?? $kind) . '” from Analytics. add_dashboard_card with kind ' . $kind . ' brings it back.'];
        }

        $card = is_numeric($ref) ? $user->dashboardCards()->find((int) $ref) : null;

        if (!$card instanceof DashboardCard) {
            throw new InvalidArgumentException('Unknown card id; call list_dashboard_cards first.');
        }

        $label = DashboardCardConfig::label($user, $card->kind, $card->config);

        return ['payload' => ['id' => (int) $card->id], 'preview' => 'Remove from Analytics → My cards: ' . ucfirst($card->kind) . ' “' . $label . '”.'];
    }

    /**
     * Numbers without chart points (keeps the tool result small).
     *
     * @param array<string, mixed> $card
     * @return array<string, mixed>
     */
    private function compact(array $card): array
    {
        // Built-in widgets (Forecast, Insights…) are computed in the app: name and place only.
        if ($card['builtin'] ?? false) {
            return ['id' => $card['id'], 'kind' => $card['kind'], 'builtin' => true, 'size' => $card['size'], 'label' => $card['label']];
        }

        $data = $card['data'] ?? [];
        $numbers = match ($card['kind']) {
            'stat' => isset($data['fields'])
                ? ['fields' => array_map(static fn (array $f): array => array_intersect_key($f, array_flip(['key', 'label', 'unit', 'value', 'previous', 'change_pct'])), $data['fields'])]
                : array_intersect_key($data, array_flip(['value', 'previous', 'change_pct'])),
            DashboardCardConfig::TRACKER => array_intersect_key($data, array_flip(['value', 'date', 'previous', 'change', 'reading', 'cost'])),
            'chart' => ['bucket' => $data['bucket'] ?? null, 'series' => array_map(static fn (array $s): array => ['label' => $s['label'], 'total' => $s['total']], $data['series'] ?? [])],
            default => ['slices' => array_map(static fn (array $s): array => ['label' => $s['label'], 'total' => $s['total'], 'share' => $s['share']], $data['slices'] ?? [])],
        };

        return [
            'id' => $card['id'],
            'kind' => $card['kind'],
            'size' => $card['size'],
            'label' => $card['label'],
            'config' => $card['config'],
            'count' => $data['count'] ?? 0,
            'unit' => $data['unit'] ?? ($data['tracker']['unit'] ?? null),
            ...$numbers,
        ];
    }
}
