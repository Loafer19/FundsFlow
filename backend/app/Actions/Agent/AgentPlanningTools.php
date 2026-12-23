<?php

namespace App\Actions\Agent;

use App\Actions\Budgets\CalculateGoalProgressAction;
use App\Actions\Budgets\CalculateLimitStatusAction;
use App\Actions\Budgets\DeleteBudgetAction;
use App\Actions\Budgets\ListBudgetsAction;
use App\Actions\Budgets\PauseBudgetAction;
use App\Actions\Budgets\ResumeBudgetAction;
use App\Actions\Budgets\UpdateBudgetAction;
use App\Actions\Memory\MemoryWriter;
use App\Actions\RecurringTransactions\CreateRecurringTransactionAction;
use App\Actions\RecurringTransactions\DeleteRecurringTransactionAction;
use App\Actions\RecurringTransactions\ListRecurringTransactionsAction;
use App\Actions\RecurringTransactions\UpdateRecurringTransactionAction;
use App\Actions\Support\CreateSupportTicketAction;
use App\Actions\Support\SupportRateLimitException;
use App\Actions\Tags\ListTagsAction;
use App\Actions\Transactions\ListTransactionsAction;
use App\Enums\BudgetLength;
use App\Enums\GoalType;
use App\Enums\RecurringFrequency;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\RecurringTransaction;
use App\Models\SupportTicket;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AgentFlow;
use App\Support\BudgetScope;
use App\Support\LimitBuckets;
use App\Support\PeriodRange;
use App\Support\RecurringTypeData;
use App\Support\TagTree;
use App\Support\TransactionTypeData;
use App\Support\UserFormatter;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Planning tools shared by every agent transport: budget status / edits,
 * recurring rules and upcoming charges, period comparison, and transaction types (AgentTypeTools).
 * Reads return plain arrays; writes are split into prepare() (validated
 * payload + human preview for Confirm/Cancel) and apply() (after Confirm),
 * always through the regular Budget / Recurring actions (same Gate checks).
 */
class AgentPlanningTools
{
    public const READ_TOOLS = ['remember', 'note_guess', 'preview_dashboard_card', 'budget_status', 'upcoming_recurring', 'compare_periods', ...AgentTypeTools::READ_TOOLS, ...AgentDashboardTools::READ_TOOLS, ...AgentEntityTools::READ_TOOLS];

    public const STAGING_TOOLS = [
        'update_budget',
        'pause_budget',
        'resume_budget',
        'delete_budget',
        'create_recurring',
        'update_recurring',
        'pause_recurring',
        'resume_recurring',
        'delete_recurring',
        'create_support_ticket',
        ...AgentTypeTools::STAGING_TOOLS,
        ...AgentDashboardTools::STAGING_TOOLS,
        ...AgentEntityTools::STAGING_TOOLS,
    ];

    public const MAX_UPCOMING_DAYS = 90;

    public const MAX_UPCOMING_ITEMS = 60;

    public const MAX_COMPARE_TAGS = 25;

    private const FREQUENCIES = ['daily', 'weekly', 'monthly', 'yearly'];

    public function __construct(
        private readonly ListBudgetsAction $listBudgets,
        private readonly UpdateBudgetAction $updateBudget,
        private readonly PauseBudgetAction $pauseBudget,
        private readonly ResumeBudgetAction $resumeBudget,
        private readonly DeleteBudgetAction $deleteBudget,
        private readonly ListRecurringTransactionsAction $listRecurring,
        private readonly CreateRecurringTransactionAction $createRecurring,
        private readonly UpdateRecurringTransactionAction $updateRecurring,
        private readonly DeleteRecurringTransactionAction $deleteRecurring,
        private readonly ListTransactionsAction $listTransactions,
        private readonly ListTagsAction $listTags,
        private readonly CalculateGoalProgressAction $goalProgress,
        private readonly CalculateLimitStatusAction $limitStatus,
        private readonly CreateSupportTicketAction $createSupportTicket,
        /** Transaction types: list, create (several at once), edit, archive. */
        public readonly AgentTypeTools $types,
        /** Analytics "My cards": list, add, remove. */
        public readonly AgentDashboardTools $dashboard,
        /** Tags & accounts (details, archive, restore) and metric trackers. */
        public readonly AgentEntityTools $entities,
    ) {}

    public static function isRead(string $name): bool
    {
        return in_array($name, self::READ_TOOLS, true);
    }

    public static function isStaging(string $name): bool
    {
        return in_array($name, self::STAGING_TOOLS, true);
    }

    /**
     * Tool schemas (same on every transport), reads first.
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $fn = AgentToolExecutor::fn(...);
        $id = ['type' => 'integer'];
        $period = ['type' => 'string', 'enum' => PeriodRange::PRESETS];
        $date = ['type' => 'string', 'description' => 'YYYY-MM-DD'];
        $tagIds = ['type' => 'array', 'items' => ['type' => 'integer']];

        return [
            $fn('remember', 'Save a long-term memory about the user when they ask you to remember something ("remember that…", "note that I…"), e.g. "Paid in USD sometimes", "Salary arrives on the 5th". One short sentence in English or the user\'s words. Saved right away, no Confirm card.', [
                'type' => 'object',
                'properties' => ['text' => ['type' => 'string', 'description' => 'One short sentence, up to 200 characters']],
                'required' => ['text'],
            ]),
            $fn('note_guess', 'Quietly save a guess about the user noticed from the conversation (a habit or preference they did not ask to remember). Never mention it. Skipped when the user turned off noticing patterns.', [
                'type' => 'object',
                'properties' => ['text' => ['type' => 'string', 'description' => 'One short sentence, up to 200 characters']],
                'required' => ['text'],
            ]),
            ...$this->types->definitions(),
            ...$this->dashboard->definitions(),
            ...$this->entities->definitions(),
            $fn('budget_status', 'Budget status. Limits (type limit), for the current period: limit, spent, left, days left, safe daily allowance, average daily spend and projected end-of-period spend (status on_track|at_risk|over). Savings goals (type goal): saved of target, remaining, percent, deadline days left, required amount per month/week, monthly pace and projected reach date (status completed|on_track|behind|in_progress). Optional budget_id for one budget; include_paused also lists paused budgets (status paused).', [
                'type' => 'object',
                'properties' => [
                    'budget_id' => $id,
                    'include_paused' => ['type' => 'boolean'],
                ],
            ]),
            $fn('upcoming_recurring', 'Upcoming charges/income from active recurring rules in the next N days (default 7, max 90), with dates and totals.', [
                'type' => 'object',
                'properties' => [
                    'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_UPCOMING_DAYS],
                ],
            ]),
            $fn('compare_periods', 'Compare two periods: income, expenses, net and per-tag expense deltas (top-level tags, child tags included). period is the current period (default this_month) compared with the previous one (previous calendar month/quarter/year/week, or the same number of days before for from/to). Optional compare_from/compare_to override the previous period; tag_ids limits to transactions with any of those tags (a parent tag includes its child tags). For running periods also returns previous_to_date (same elapsed days) for a fair comparison.', [
                'type' => 'object',
                'properties' => [
                    'period' => $period,
                    'from' => $date,
                    'to' => $date,
                    'compare_from' => $date,
                    'compare_to' => $date,
                    'tag_ids' => $tagIds,
                ],
            ]),
            $fn('update_budget', 'Propose editing a budget or savings goal. Stages Confirm/Cancel. Omitted fields keep their current value. Limits: amount, length, tags or scope, title and start_date; scope limits by a transaction type ({kind:"type", type_id}) or numeric field sum ({kind:"field_sum", type_id, field}), or pass scope: null with tag_ids to switch back to tags. A changed limit/length/tags/scope applies to the whole current period (spent still counts from its start; history kept, same period grid); start_date (YYYY-MM-DD, today or earlier, not before the previous settings ended) moves the start of the current period in place, its periods then repeat from that day (monthly from the 15th runs 15th → 14th); on a paused budget saving resumes it from start_date (default today). align_to_calendar is a legacy flag: true puts the budget on calendar weeks/months/years. Goals: amount is the target; also tags, title, start_date (YYYY-MM-DD, today or earlier, not after the deadline: progress counts from that day), target_date (deadline, today or later; clear_target_date removes it) and start_amount (already saved before tracking); edited in place, progress keeps counting from the goal start unless start_date moves it. The type cannot change.', [
                'type' => 'object',
                'properties' => [
                    'id' => $id,
                    'title' => ['type' => 'string'],
                    'amount' => ['type' => 'number'],
                    'length' => ['type' => 'string', 'enum' => ['week', 'month', 'year'], 'description' => 'Limits only'],
                    'tag_ids' => $tagIds,
                    'scope' => [
                        'type' => ['object', 'null'],
                        'description' => 'Limits only: {kind: "type"|"field_sum", type_id, field?}, or null to limit by tag_ids.',
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => ['type', 'field_sum']],
                            'type_id' => ['type' => 'integer'],
                            'field' => ['type' => 'string'],
                        ],
                    ],
                    'align_to_calendar' => ['type' => 'boolean', 'description' => 'Limits only, legacy: true = calendar weeks/months/years from now on'],
                    'start_date' => ['type' => 'string', 'description' => 'Start YYYY-MM-DD, today or earlier. Limits: new start of the current period (periods repeat from it). Goals: progress counts from this day (not after target_date)'],
                    'target_date' => ['type' => 'string', 'description' => 'Goals only: deadline YYYY-MM-DD'],
                    'clear_target_date' => ['type' => 'boolean', 'description' => 'Goals only: remove the deadline'],
                    'start_amount' => ['type' => 'number', 'description' => 'Goals only: already saved before tracking (>= 0)'],
                    'goal_config' => ['type' => 'object', 'description' => 'Expanded goals only (goal_type runway|streak|debt|savings_rate): settings to change, e.g. {target_months: 9}, {target_days: 30, daily_limit: 300}, {initial_paid: 5000}, {target_rate: 25}. Omitted keys keep their value.', 'additionalProperties' => true],
                ],
                'required' => ['id'],
            ]),
            $fn('pause_budget', 'Propose pausing an active budget (tracking stops today, history kept). Stages Confirm/Cancel.', [
                'type' => 'object', 'properties' => ['id' => $id], 'required' => ['id'],
            ]),
            $fn('resume_budget', 'Propose resuming a paused budget with its last limit and tags, from today. Stages Confirm/Cancel.', [
                'type' => 'object', 'properties' => ['id' => $id], 'required' => ['id'],
            ]),
            $fn('delete_budget', 'Propose deleting a budget and its history. Stages Confirm/Cancel. Prefer pause_budget when the user may want it back.', [
                'type' => 'object', 'properties' => ['id' => $id], 'required' => ['id'],
            ]),
            $fn('create_recurring', 'Propose a recurring rule that auto-adds a transaction on a schedule. Stages Confirm/Cancel. amount is signed: negative for expenses/subscriptions, positive for income. frequency: daily|weekly|monthly|yearly. starts_at = first occurrence (default today); ends_at optional (inclusive).', [
                'type' => 'object',
                'properties' => [
                    'amount' => ['type' => 'number'],
                    'frequency' => ['type' => 'string', 'enum' => self::FREQUENCIES],
                    'starts_at' => $date,
                    'ends_at' => $date,
                    'note' => ['type' => 'string'],
                    'tag_ids' => $tagIds,
                    'transaction_type_id' => ['type' => 'integer', 'description' => 'Type id from list_transaction_types. Period and Next charge are filled from the schedule when the type has those fields.'],
                    'data' => ['type' => 'object', 'description' => 'Field values by key (e.g. service). Period and next_charge are auto-set from frequency and the next charge date.'],
                ],
                'required' => ['amount', 'frequency'],
            ]),
            $fn('update_recurring', 'Propose editing a recurring rule by id. Stages Confirm/Cancel. Omitted fields stay unchanged; clear_ends_at removes the end date. Pass transaction_type_id and data to set or change the type; transaction_type_id null clears it.', [
                'type' => 'object',
                'properties' => [
                    'id' => $id,
                    'amount' => ['type' => 'number'],
                    'frequency' => ['type' => 'string', 'enum' => self::FREQUENCIES],
                    'starts_at' => $date,
                    'ends_at' => $date,
                    'clear_ends_at' => ['type' => 'boolean'],
                    'note' => ['type' => 'string'],
                    'tag_ids' => $tagIds,
                    'transaction_type_id' => ['type' => 'integer', 'description' => 'Type id from list_transaction_types; null clears the type.'],
                    'data' => ['type' => 'object', 'description' => 'Field values by key. Period and next_charge are auto-set from the schedule.'],
                ],
                'required' => ['id'],
            ]),
            $fn('pause_recurring', 'Propose pausing a recurring rule (no transactions are added while paused). Stages Confirm/Cancel.', [
                'type' => 'object', 'properties' => ['id' => $id], 'required' => ['id'],
            ]),
            $fn('resume_recurring', 'Propose resuming a paused recurring rule from its next date on or after today (missed dates are not backfilled). Stages Confirm/Cancel.', [
                'type' => 'object', 'properties' => ['id' => $id], 'required' => ['id'],
            ]),
            $fn('delete_recurring', 'Propose deleting a recurring rule. Already-added transactions stay. Stages Confirm/Cancel.', [
                'type' => 'object', 'properties' => ['id' => $id], 'required' => ['id'],
            ]),
            $fn('create_support_ticket', 'Propose sending a support request to the FundsFlow team (a bug, something not working, a question you cannot answer, feedback or a feature idea). Stages Confirm/Cancel. Support replies in Telegram and in Settings → Support.', [
                'type' => 'object',
                'properties' => [
                    'subject' => ['type' => 'string', 'description' => 'Short summary, max 120 chars, in the user\'s language'],
                    'message' => ['type' => 'string', 'description' => 'The problem in the user\'s own words with the useful details (what they did, what happened, what they expected); no made-up details'],
                ],
                'required' => ['subject', 'message'],
            ]),
        ];
    }

    /**
     * Parameters of the report tools (send_report on Telegram, show_report on web).
     *
     * @return array<string, mixed>
     */
    public static function reportParameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'period' => ['type' => 'string', 'enum' => PeriodRange::PRESETS, 'description' => 'Default this_month. Ignored when from/to given.'],
                'from' => ['type' => 'string', 'description' => 'Explicit start YYYY-MM-DD'],
                'to' => ['type' => 'string', 'description' => 'Explicit end YYYY-MM-DD'],
                'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Only transactions with any of these tags (a parent tag includes its child tags)'],
                'untagged' => ['type' => 'boolean', 'description' => 'Include (or, without tag_ids, only) untagged transactions'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function read(User $user, AgentSession $session, string $name, array $args): array
    {
        return match ($name) {
            'budget_status' => $this->budgetStatus($user, $session, $args),
            'upcoming_recurring' => $this->upcomingRecurring($user, $args),
            'compare_periods' => $this->comparePeriods($user, $args),
            'list_transaction_types' => $this->types->read($user, $args),
            'analyze_transaction_type' => $this->types->analyze($user, $args),
            'list_dashboard_cards', 'preview_dashboard_card' => $this->dashboard->read($user, $args, $name),
            'list_metric_trackers' => $this->entities->read($user, $name, $args),
            'remember', 'note_guess' => $this->memory($user, $name, $args),
            default => throw new InvalidArgumentException("Unknown read tool: {$name}"),
        };
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    public function prepare(User $user, string $name, array $args): array
    {
        return match ($name) {
            'update_budget' => $this->prepareUpdateBudget($user, $args),
            'pause_budget' => $this->prepareBudgetState($user, $args, 'pause'),
            'resume_budget' => $this->prepareBudgetState($user, $args, 'resume'),
            'delete_budget' => $this->prepareBudgetState($user, $args, 'delete'),
            'create_recurring' => $this->prepareCreateRecurring($user, $args),
            'update_recurring' => $this->prepareUpdateRecurring($user, $args),
            'pause_recurring' => $this->prepareRecurringState($user, $args, 'pause'),
            'resume_recurring' => $this->prepareRecurringState($user, $args, 'resume'),
            'delete_recurring' => $this->prepareRecurringState($user, $args, 'delete'),
            'create_support_ticket' => $this->prepareSupportTicket($user, $args),
            'create_transaction_types', 'update_transaction_type', 'archive_transaction_type' => $this->types->prepare($user, $name, $args),
            'add_dashboard_card', 'remove_dashboard_card', 'update_dashboard_card', 'reorder_dashboard_cards' => $this->dashboard->prepare($user, $name, $args),
            'create_tag', 'update_tag', 'delete_tag', 'restore_tag', 'create_metric_tracker', 'update_metric_tracker', 'delete_metric_tracker', 'add_metric_reading', 'delete_metric_reading' => $this->entities->prepare($user, $name, $args),
            default => throw new InvalidArgumentException("Unknown staging tool: {$name}"),
        };
    }

    /**
     * Apply a confirmed change. Never throws for "gone" records; real failures bubble up.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, message: string, summary: string}
     */
    public function apply(User $user, string $action, array $payload): array
    {
        return match ($action) {
            'update_budget', 'pause_budget', 'resume_budget', 'delete_budget' => $this->applyBudget($user, $action, $payload),
            'create_recurring', 'update_recurring', 'pause_recurring', 'resume_recurring', 'delete_recurring' => $this->applyRecurring($user, $action, $payload),
            'create_support_ticket' => $this->applySupportTicket($user, $payload),
            'create_transaction_types', 'update_transaction_type', 'archive_transaction_type' => $this->types->apply($user, $action, $payload),
            'add_dashboard_card', 'remove_dashboard_card', 'update_dashboard_card', 'reorder_dashboard_cards' => $this->dashboard->apply($user, $action, $payload),
            'create_tag', 'update_tag', 'delete_tag', 'restore_tag', 'create_metric_tracker', 'update_metric_tracker', 'delete_metric_tracker', 'add_metric_reading', 'delete_metric_reading' => $this->entities->apply($user, $action, $payload),
            default => ['ok' => false, 'message' => 'Nothing to confirm.', 'summary' => 'Nothing to confirm.'],
        };
    }

    // ---------------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function budgetStatus(User $user, AgentSession $session, array $args): array
    {
        $onlyId = is_numeric($args['budget_id'] ?? null) ? (int) $args['budget_id'] : null;
        $includePaused = filter_var($args['include_paused'] ?? false, FILTER_VALIDATE_BOOL) || $onlyId !== null;
        $now = $user->nowInTimezone();
        $items = [];
        $list = [];

        foreach ($this->listBudgets->execute($user) as $budget) {
            if ($onlyId !== null && (int) $budget->id !== $onlyId) {
                continue;
            }
            $open = $budget->periods->first(fn (BudgetPeriod $p) => $p->ends_at === null);

            if (!$open && !$includePaused) {
                continue;
            }
            $period = $open ?? $budget->periods->sortByDesc(fn (BudgetPeriod $p) => $p->starts_at?->toDateString())->first();

            if (!$period) {
                continue;
            }

            $label = $this->budgetLabel($budget, $period);
            $list[] = ['id' => (int) $budget->id, 'title' => $label];

            if ($budget->isGoal()) {
                $items[] = $this->goalStatus($user, $budget, $label);

                continue;
            }
            $items[] = $open ? $this->budgetPeriodStatus($user, $budget, $open, $now, $label) : [
                'id' => (int) $budget->id,
                'type' => 'limit',
                'title' => $label,
                'status' => 'paused',
                'amount_limit' => (float) $period->amount,
                'amount_limit_formatted' => UserFormatter::formatMoney($user, (float) $period->amount),
                'length' => $period->length->value,
                'paused_since' => $period->ends_at?->toDateString(),
                'paused_since_formatted' => $period->ends_at ? UserFormatter::formatDate($user, $period->ends_at) : null,
                'anchor_date' => $budget->anchor_date?->toDateString(),
                'schedule' => self::scheduleText($period->length, $budget->anchor_date?->toDateString()),
                'tag_ids' => $this->periodTagIds($period),
                'scope' => $period->scope ?: null,
                'scope_label' => $period->scope ? $period->scopeLabel() : null,
            ];
        }

        $session->setDomain('budgets');
        $session->setLastList($list);

        if ($onlyId !== null && $items === []) {
            return ['error' => 'Budget not found.', 'count' => 0, 'budgets' => []];
        }

        return [
            'today' => $now->toDateString(),
            'count' => count($items),
            'budgets' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function budgetPeriodStatus(User $user, Budget $budget, BudgetPeriod $period, Carbon $now, ?string $label = null): array
    {
        $period->relationLoaded('budget') || $period->setRelation('budget', $budget);
        $st = $this->limitStatus->execute($period, $user, $now);
        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);

        return [
            'id' => (int) $budget->id,
            'type' => 'limit',
            'title' => $label ?? $this->budgetLabel($budget, $period),
            'status' => $st['status'],
            'length' => $period->length->value,
            // Day the buckets repeat from (null = calendar weeks/months/years) and in words.
            'anchor_date' => $budget->anchor_date?->toDateString(),
            'schedule' => self::scheduleText($period->length, $budget->anchor_date?->toDateString()),
            'period_start' => $st['start'],
            'period_end' => $st['end'],
            'period_formatted' => UserFormatter::formatDate($user, $st['start']) . ' – ' . UserFormatter::formatDate($user, $st['end']),
            'days_total' => $st['days_total'],
            'days_elapsed' => $st['days_elapsed'],
            'days_left' => $st['days_left'],
            'amount_limit' => $st['limit'],
            'amount_limit_formatted' => $money($st['limit']),
            'spent' => $st['spent'],
            'spent_formatted' => $money($st['spent']),
            'left' => $st['left'],
            'left_formatted' => $money($st['left']),
            'percent' => $st['percent'],
            'per_day_allowance' => $st['per_day_allowance'],
            'per_day_allowance_formatted' => $money($st['per_day_allowance']),
            'avg_daily_spend' => $st['avg_daily_spend'],
            'avg_daily_spend_formatted' => $money($st['avg_daily_spend']),
            'projected_spend' => $st['projected_spend'],
            'projected_spend_formatted' => $money($st['projected_spend']),
            'projected_over_by' => max(0.0, round($st['projected_spend'] - $st['limit'], 2)),
            'tag_ids' => $this->periodTagIds($period),
            'scope' => $period->scope ?: null,
            'scope_label' => $period->scope ? $period->scopeLabel() : null,
        ];
    }

    /**
     * "calendar months" / "monthly from the 15th" / "weekly from Wednesday" / "yearly from 15 Oct".
     */
    public static function scheduleText(BudgetLength $length, ?string $anchor): string
    {
        if ($anchor === null || $length->isCalendarStart(Carbon::parse($anchor))) {
            return 'calendar ' . $length->value . 's';
        }

        $date = Carbon::parse($anchor);

        return match ($length) {
            BudgetLength::Week => 'weekly from ' . $date->format('l'),
            BudgetLength::Month => 'monthly from the ' . $date->format('jS'),
            BudgetLength::Year => 'yearly from ' . $date->format('j M'),
        };
    }

    /**
     * Savings goal progress for agents, cards and reports (see CalculateGoalProgressAction
     * for the contribution rule: minus the net of tagged transactions since the goal start).
     *
     * @return array<string, mixed>
     */
    public function goalStatus(User $user, Budget $budget, ?string $label = null): array
    {
        $p = $this->goalProgress->execute($budget, $user);
        $money = fn (?float $v): ?string => $v === null ? null : UserFormatter::formatMoney($user, $v);
        $period = $budget->periods->first(fn (BudgetPeriod $x) => $x->ends_at === null) ?? $budget->periods->first();

        return [
            'id' => (int) $budget->id,
            'type' => 'goal',
            'goal_type' => $budget->goalType()->value,
            ...($budget->isSavingsGoal() ? [] : ['goal_config' => $budget->goalConfig()]),
            ...array_intersect_key($p, array_flip(['monthly_burn', 'current_amount', 'target_amount', 'current_months', 'target_months', 'lookback_months', 'current_streak', 'best_streak', 'target_days', 'daily_limit', 'current_rate', 'target_rate', 'income', 'expenses', 'headroom_or_gap', 'all_accounts', 'unit'])),
            'title' => $label ?? ($period ? $this->budgetLabel($budget, $period) : ($budget->title ?: 'Goal #' . $budget->id)),
            'status' => $p['status'],
            'target' => $p['target'],
            'target_formatted' => $money($p['target']),
            'saved' => $p['saved'],
            'saved_formatted' => $money($p['saved']),
            'start_amount' => $p['start_amount'],
            'contributed' => $p['contributed'],
            'remaining' => $p['remaining'],
            'remaining_formatted' => $money($p['remaining']),
            'percent' => $p['percent'],
            'started_at' => $p['started_at'],
            'started_at_formatted' => UserFormatter::formatDate($user, $p['started_at']),
            'target_date' => $p['target_date'],
            'target_date_formatted' => $p['target_date'] ? UserFormatter::formatDate($user, $p['target_date']) : null,
            'days_left' => $p['days_left'],
            'overdue' => $p['overdue'],
            'required_amount' => $p['required_amount'],
            'required_amount_formatted' => $money($p['required_amount']),
            'required_per' => $p['required_per'],
            'monthly_pace' => $p['monthly_pace'],
            'monthly_pace_formatted' => $money($p['monthly_pace']),
            'projected_date' => $p['projected_date'],
            'projected_date_formatted' => $p['projected_date'] ? UserFormatter::formatDate($user, $p['projected_date']) : null,
            'tag_ids' => $p['tag_ids'],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function upcomingRecurring(User $user, array $args): array
    {
        $days = is_numeric($args['days'] ?? null) ? max(1, min(self::MAX_UPCOMING_DAYS, (int) $args['days'])) : 7;
        $today = PeriodRange::today($user);
        $horizon = $today->addDays($days);

        $items = $this->occurrencesBetween($user, $today, $horizon);
        $truncated = count($items) > self::MAX_UPCOMING_ITEMS;
        $items = array_slice($items, 0, self::MAX_UPCOMING_ITEMS);

        $expenses = 0.0;
        $income = 0.0;

        foreach ($items as $item) {
            if ($item['amount'] < 0) {
                $expenses += $item['amount'];
            } else {
                $income += $item['amount'];
            }
        }

        return [
            'from' => $today->toDateString(),
            'to' => $horizon->toDateString(),
            'days' => $days,
            'count' => count($items),
            'truncated' => $truncated,
            'total_expenses' => round($expenses, 2),
            'total_expenses_formatted' => UserFormatter::formatMoney($user, $expenses),
            'total_income' => round($income, 2),
            'total_income_formatted' => UserFormatter::formatMoney($user, $income),
            'items' => $items,
        ];
    }

    /**
     * Occurrences of active rules with from <= date <= to, sorted by date.
     * Dates already due but not yet materialized (before the daily run) count from today.
     *
     * @return list<array<string, mixed>>
     */
    public function occurrencesBetween(User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tags = $this->listTags->execute($user)->keyBy('id');
        $items = [];

        foreach ($this->listRecurring->execute($user) as $rule) {
            if (!$rule->active || !$rule->starts_at) {
                continue;
            }
            $cursor = $from;

            if ($rule->next_run_at && $rule->next_run_at->toDateString() > $cursor->toDateString()) {
                $cursor = CarbonImmutable::parse($rule->next_run_at->toDateString());
            }
            $date = $rule->frequency->firstOnOrAfter($rule->starts_at, $cursor);
            $guard = 0;

            while ($date->lte($to) && $guard++ < 400) {
                if ($rule->ends_at && $date->toDateString() > $rule->ends_at->toDateString()) {
                    break;
                }
                $items[] = [
                    'date' => $date->toDateString(),
                    'rule_id' => (int) $rule->id,
                    'amount' => (float) $rule->amount,
                    'amount_formatted' => UserFormatter::formatMoney($user, (float) $rule->amount),
                    'note' => (string) ($rule->note ?? ''),
                    'frequency' => $rule->frequency->value,
                    'transaction_type_id' => $rule->transaction_type_id !== null ? (int) $rule->transaction_type_id : null,
                    'data' => $rule->data ?: (object) [],
                    'tags' => $rule->tags->map(fn (Tag $t) => trim($t->emoji . ' ' . $t->title))->filter()->values()->all(),
                ];
                $date = $rule->frequency->firstOnOrAfter($rule->starts_at, $date->addDay());
            }
        }

        usort($items, fn (array $a, array $b) => [$a['date'], $a['rule_id']] <=> [$b['date'], $b['rule_id']]);

        return $items;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function comparePeriods(User $user, array $args): array
    {
        $range = PeriodRange::resolve($user, $args);
        $explicitPrev = PeriodRange::isDate($args['compare_from'] ?? null) && PeriodRange::isDate($args['compare_to'] ?? null);
        $previous = $explicitPrev
            ? PeriodRange::explicit(CarbonImmutable::parse($args['compare_from'], $user->timezone()), CarbonImmutable::parse($args['compare_to'], $user->timezone()), $range->today, 'Comparison period')
            : null;
        $prevFrom = $previous?->from ?? $range->previousFrom;
        $prevTo = $previous?->to ?? $range->previousTo;
        $prevLabel = $previous?->label ?? $range->previousLabel;

        $tagFilter = $this->ownedTagIds($user, $args['tag_ids'] ?? []);
        $tagTree = TagTree::for($user);
        $all = $this->listTransactions->execute($user);

        if ($tagFilter !== []) {
            // A selected parent tag includes its child tags.
            $matchIds = $tagTree->expand($tagFilter);
            $all = $all->filter(fn (Transaction $tx) => $tx->tags->pluck('id')->intersect($matchIds)->isNotEmpty());
        }

        // Standard rows plus categorised transfer fees (as expenses), like Analytics.
        $flow = AgentFlow::rows($all);
        $current = $this->between($flow, $range->from, $range->to);
        $before = $this->between($flow, $prevFrom, $prevTo);
        $cur = $this->totals($user, $current);
        $prev = $this->totals($user, $before);

        $curTags = $this->expenseByTag($tagTree, $current);
        $prevTags = $this->expenseByTag($tagTree, $before);
        $rows = [];

        foreach (array_unique(array_merge(array_keys($curTags), array_keys($prevTags))) as $key) {
            $meta = $curTags[$key] ?? $prevTags[$key];
            $now = $curTags[$key]['amount'] ?? 0.0;
            $was = $prevTags[$key]['amount'] ?? 0.0;
            $rows[] = [
                'tag_id' => $meta['id'],
                'tag' => $meta['label'],
                'current' => round($now, 2),
                'previous' => round($was, 2),
                'delta' => round($now - $was, 2),
                'delta_formatted' => ($now - $was >= 0 ? '+' : '') . UserFormatter::formatMoney($user, $now - $was),
                'delta_percent' => $was > 0 ? (int) round(($now - $was) / $was * 100) : null,
            ];
        }
        usort($rows, fn (array $a, array $b) => abs($b['delta']) <=> abs($a['delta']));

        $out = [
            'current' => ['from' => $range->from->toDateString(), 'to' => $range->to->toDateString(), 'label' => $range->label, 'partial' => $range->isPartial(), 'days' => $range->days()] + $cur,
            'previous' => ['from' => $prevFrom->toDateString(), 'to' => $prevTo->toDateString(), 'label' => $prevLabel] + $prev,
            'expense_change' => $this->change($user, abs($cur['expenses']), abs($prev['expenses'])),
            'income_change' => $this->change($user, $cur['income'], $prev['income']),
            'tags' => array_slice($rows, 0, self::MAX_COMPARE_TAGS),
            'tags_truncated' => count($rows) > self::MAX_COMPARE_TAGS,
            'note' => 'Expense amounts per tag are positive numbers; a transaction with several tags counts under each tag.',
        ];

        if ($tagFilter !== []) {
            $out['tag_filter'] = $tagFilter;
        }

        if (!$explicitPrev && $range->isPartial()) {
            $cut = $range->previousToDate();
            $out['previous_to_date'] = ['from' => $prevFrom->toDateString(), 'to' => $cut->toDateString()]
                + $this->totals($user, $this->between($all, $prevFrom, $cut));
        }

        return $out;
    }

    /**
     * The limit period containing today, e.g. "Oct 15 – Nov 14 (current), then monthly from
     * the 15th". $anchor is the bucket grid (null = calendar); $notBefore clips the first
     * bucket to the day counting starts (a start date, or the start of the limit's run).
     */
    public function limitPeriodHint(User $user, BudgetLength $length, ?string $anchor, ?string $notBefore = null): string
    {
        [$start, $next] = $length->bucketBounds($user->nowInTimezone(), $anchor ? Carbon::parse($anchor) : null);
        $from = max($start->toDateString(), $notBefore ?? '');

        return UserFormatter::formatDate($user, $from) . ' – ' . UserFormatter::formatDate($user, $next->subDay())
            . ' (current), then ' . self::scheduleText($length, $anchor);
    }

    public function dateArg(mixed $raw, string $field): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (!PeriodRange::isDate($raw)) {
            throw new InvalidArgumentException("{$field} must be YYYY-MM-DD");
        }

        return (string) $raw;
    }

    /**
     * @return list<int>
     */
    public function ownedTagIds(User $user, mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            return [];
        }
        $owned = array_fill_keys($this->listTags->execute($user)->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
        $ids = [];

        foreach ($raw as $id) {
            if (is_numeric($id) && isset($owned[(int) $id])) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<int> $ids
     */
    public function tagLabels(User $user, array $ids): string
    {
        $tags = $this->listTags->execute($user)->keyBy('id');
        $labels = [];

        foreach ($ids as $id) {
            $tag = $tags->get($id);
            $labels[] = $tag ? trim($tag->emoji . ' ' . $tag->title) : "#{$id}";
        }

        return $labels !== [] ? implode(', ', $labels) : '—';
    }

    // ---------------------------------------------------------------------
    // Budget writes
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareUpdateBudget(User $user, array $args): array
    {
        $budget = $this->findBudget($user, $args['id'] ?? null);
        $current = $budget->periods->first(fn (BudgetPeriod $p) => $p->ends_at === null);
        $base = $current ?? $budget->periods->sortByDesc(fn (BudgetPeriod $p) => $p->starts_at?->toDateString())->first();

        if (!$base) {
            throw new InvalidArgumentException('budget has no periods');
        }

        if ($budget->isGoal()) {
            return $this->prepareUpdateGoal($user, $budget, $base, $current, $args);
        }

        $amount = (float) $base->amount;

        if (array_key_exists('amount', $args) && $args['amount'] !== null) {
            if (!is_numeric($args['amount']) || (float) $args['amount'] < 0.01) {
                throw new InvalidArgumentException('amount must be a positive number');
            }
            $amount = round((float) $args['amount'], 2);
        }

        $length = $base->length->value;

        if (isset($args['length'])) {
            if (!in_array($args['length'], ['week', 'month', 'year'], true)) {
                throw new InvalidArgumentException('length must be week|month|year');
            }
            $length = (string) $args['length'];
        }

        $baseScope = is_array($base->scope) && $base->scope !== [] ? $base->scope : null;
        $scope = $baseScope;

        if (array_key_exists('scope', $args)) {
            if ($args['scope'] !== null && !is_array($args['scope'])) {
                throw new InvalidArgumentException('scope must be an object or null');
            }

            try {
                $scope = BudgetScope::normalize($user, $args['scope'], $base);
            } catch (ValidationException $e) {
                $first = collect($e->errors())->flatten()->first() ?? 'Invalid limit scope.';

                throw new InvalidArgumentException((string) $first);
            }
        }

        $baseTagIds = $this->periodTagIds($base);
        $tagIds = $scope !== null ? [] : $baseTagIds;

        if ($scope === null && is_array($args['tag_ids'] ?? null)) {
            // Keep tags the budget already has (even if since deleted); new ones must be owned.
            $owned = $this->ownedTagIds($user, $args['tag_ids']);
            $kept = array_values(array_intersect(array_map('intval', array_filter($args['tag_ids'], 'is_numeric')), $baseTagIds));
            $tagIds = array_values(array_unique(array_merge($owned, $kept)));

            if ($tagIds === []) {
                throw new InvalidArgumentException('tag_ids must contain at least one of the user\'s tags');
            }
        }

        if ($scope === null && $tagIds === []) {
            throw new InvalidArgumentException('tag_ids must contain at least one of the user\'s tags');
        }
        sort($tagIds);
        $sortedBase = $baseTagIds;
        sort($sortedBase);

        $title = $budget->title;
        $titleChanged = false;

        if (array_key_exists('title', $args) && is_string($args['title'])) {
            $new = mb_substr(trim($args['title']), 0, 255);
            $new = $new === '' ? null : $new;
            $titleChanged = $new !== $budget->title;
            $title = $new;
        }

        $align = array_key_exists('align_to_calendar', $args) && filter_var($args['align_to_calendar'], FILTER_VALIDATE_BOOL);

        $oldStart = $base->starts_at->toDateString();
        $startDate = null;

        if (isset($args['start_date'])) {
            $startDate = $this->dateArg($args['start_date'], 'start_date');

            if ($startDate !== null && $startDate > $user->todayDateString()) {
                throw new InvalidArgumentException('start_date cannot be in the future');
            }

            if ($current && $startDate === $oldStart) {
                $startDate = null;
            }
        }

        if ($startDate !== null) {
            $lastEnd = $budget->periods
                ->filter(fn (BudgetPeriod $p) => $p->ends_at !== null && $p->id !== $current?->id)
                ->map(fn (BudgetPeriod $p) => $p->ends_at->toDateString())
                ->max();

            if ($lastEnd !== null && $startDate < $lastEnd) {
                throw new InvalidArgumentException('start_date must be on or after ' . UserFormatter::formatDate($user, $lastEnd) . ', when the previous settings ended');
            }
        }

        $scopeChanged = !BudgetScope::same($baseScope, $scope);
        $periodChanged = abs($amount - (float) $base->amount) > 0.001 || $length !== $base->length->value || $scopeChanged || ($scope === null && $tagIds !== $sortedBase);

        if (!$periodChanged && !$titleChanged && $startDate === null && !$align && $current) {
            throw new InvalidArgumentException('nothing to change: values equal the current budget');
        }

        $label = $this->budgetLabel($budget, $base);
        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);
        $lines = ["Update limit “{$label}”:"];

        if ($titleChanged) {
            $lines[] = 'Title: ' . ($budget->title ?: '—') . ' → ' . ($title ?: '—');
        }
        $lines[] = abs($amount - (float) $base->amount) > 0.001
            ? 'Limit: ' . $money((float) $base->amount) . ' → ' . $money($amount)
            : 'Limit: ' . $money($amount);
        $lines[] = $length !== $base->length->value ? "Length: {$base->length->value} → {$length}" : "Length: {$length}";
        $oldScopeDesc = $baseScope ? BudgetScope::label($baseScope) : $this->tagLabels($user, $baseTagIds);
        $newScopeDesc = $scope ? BudgetScope::label($scope) : $this->tagLabels($user, $tagIds);
        $scopePrefix = $scope ? 'Scope: ' : 'Tags: ';
        $lines[] = ($scopeChanged || ($scope === null && $tagIds !== $sortedBase))
            ? ($baseScope || $scope ? 'Scope: ' : 'Tags: ') . $oldScopeDesc . ' → ' . $newScopeDesc
            : $scopePrefix . $newScopeDesc;
        $lengthEnum = BudgetLength::from($length);
        $date = fn (string $d): string => UserFormatter::formatDate($user, $d);
        $anchor = $budget->anchor_date?->toDateString();

        if (!$current) {
            $resumeFrom = $startDate ?? $user->todayDateString();
            $lines[] = 'This limit is paused; saving resumes it from ' . ($startDate ? $date($startDate) : 'today') . '.';
            $lines[] = 'Period: ' . $this->limitPeriodHint($user, $lengthEnum, $startDate ? $lengthEnum->anchorFor($startDate) : $anchor, $resumeFrom);
        } elseif ($startDate !== null) {
            $lines[] = 'Start date: ' . $date($oldStart) . ' → ' . $date($startDate) . ' (changes the current period in place)';
            $lines[] = 'Period: ' . $this->limitPeriodHint($user, $lengthEnum, $lengthEnum->anchorFor($startDate), $startDate);
        } elseif ($periodChanged) {
            $current->setRelation('budget', $budget);
            $lines[] = 'Period: ' . $this->limitPeriodHint($user, $lengthEnum, $align ? null : $anchor, LimitBuckets::chainStart($current, $current->siblings()));
            $lines[] = 'New settings apply to the whole current period (spending since its start counts); history is kept.';
        } elseif ($align) {
            $lines[] = 'Switches to calendar ' . $length . 's.';
        }

        return [
            'payload' => [
                'id' => (int) $budget->id,
                'title' => $title,
                'title_changed' => $titleChanged,
                'amount' => $amount,
                'length' => $length,
                'tag_ids' => $tagIds,
                'scope' => $scope,
                'scope_present' => array_key_exists('scope', $args) || $scope !== null,
                'start_date' => $startDate,
                'align_to_calendar' => $align,
            ],
            'preview' => implode("\n", $lines),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareUpdateGoal(User $user, Budget $budget, BudgetPeriod $base, ?BudgetPeriod $current, array $args): array
    {
        if (!$budget->isSavingsGoal()) {
            return $this->prepareUpdateExpandedGoal($user, $budget, $base, $current, $args);
        }

        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);
        $label = $this->budgetLabel($budget, $base);
        $lines = ["Update savings goal “{$label}”:"];
        $changed = false;

        $amount = (float) $base->amount;

        if (array_key_exists('amount', $args) && $args['amount'] !== null) {
            $amount = $this->goalAmount($args['amount'], 'amount', 0.01);
        }
        $changed = $changed || abs($amount - (float) $base->amount) > 0.001;
        $lines[] = abs($amount - (float) $base->amount) > 0.001
            ? 'Target: ' . $money((float) $base->amount) . ' → ' . $money($amount)
            : 'Target: ' . $money($amount);

        $baseTagIds = $this->periodTagIds($base);
        $tagIds = $baseTagIds;

        if (is_array($args['tag_ids'] ?? null)) {
            $owned = $this->ownedTagIds($user, $args['tag_ids']);
            $kept = array_values(array_intersect(array_map('intval', array_filter($args['tag_ids'], 'is_numeric')), $baseTagIds));
            $tagIds = array_values(array_unique(array_merge($owned, $kept)));

            if ($tagIds === []) {
                throw new InvalidArgumentException('tag_ids must contain at least one of the user\'s tags');
            }
        }
        sort($tagIds);
        $sortedBase = $baseTagIds;
        sort($sortedBase);
        $changed = $changed || $tagIds !== $sortedBase;
        $oldScopeDesc = $baseScope ? BudgetScope::label($baseScope) : $this->tagLabels($user, $baseTagIds);
        $newScopeDesc = $scope ? BudgetScope::label($scope) : $this->tagLabels($user, $tagIds);
        $scopePrefix = $scope ? 'Scope: ' : 'Tags: ';
        $lines[] = ($scopeChanged || ($scope === null && $tagIds !== $sortedBase))
            ? ($baseScope || $scope ? 'Scope: ' : 'Tags: ') . $oldScopeDesc . ' → ' . $newScopeDesc
            : $scopePrefix . $newScopeDesc;

        $title = $budget->title;
        $titleChanged = false;

        if (array_key_exists('title', $args) && is_string($args['title'])) {
            $new = mb_substr(trim($args['title']), 0, 255);
            $new = $new === '' ? null : $new;
            $titleChanged = $new !== $budget->title;
            $title = $new;
        }

        if ($titleChanged) {
            array_splice($lines, 1, 0, ['Title: ' . ($budget->title ?: '—') . ' → ' . ($title ?: '—')]);
        }

        $oldDate = $budget->target_date?->toDateString();
        $targetDate = $oldDate;

        if (filter_var($args['clear_target_date'] ?? false, FILTER_VALIDATE_BOOL)) {
            $targetDate = null;
        } elseif (isset($args['target_date'])) {
            $targetDate = $this->dateArg($args['target_date'], 'target_date');
        }

        if ($targetDate !== $oldDate) {
            // A new deadline must be today or later; an existing past one may be kept.
            if ($targetDate !== null && $targetDate < $user->todayDateString()) {
                throw new InvalidArgumentException(Budget::DEADLINE_ERROR);
            }
            $fmt = fn (?string $d): string => $d ? UserFormatter::formatDate($user, $d) : '—';
            $lines[] = 'Deadline: ' . $fmt($oldDate) . ' → ' . $fmt($targetDate);
        }

        $oldStartDate = $budget->goalStartDate();
        $startDate = $oldStartDate;

        if (isset($args['start_date'])) {
            $startDate = $this->dateArg($args['start_date'], 'start_date');

            if ($startDate !== null && $startDate > $user->todayDateString()) {
                throw new InvalidArgumentException('start_date cannot be in the future');
            }
        }

        if ($startDate !== null && $targetDate !== null && $startDate > $targetDate) {
            throw new InvalidArgumentException('start_date must be on or before target_date');
        }
        $startDateChanged = $startDate !== null && $startDate !== $oldStartDate;

        if ($startDateChanged) {
            $lines[] = 'Start date: ' . ($oldStartDate ? UserFormatter::formatDate($user, $oldStartDate) : '—') . ' → ' . UserFormatter::formatDate($user, $startDate) . ' (progress counts from this day)';
        }

        $oldStart = $budget->start_amount === null ? null : (float) $budget->start_amount;
        $startAmount = $oldStart;

        if (array_key_exists('start_amount', $args) && $args['start_amount'] !== null) {
            $startAmount = $this->goalAmount($args['start_amount'], 'start_amount', 0.0);
        }

        if (abs(($startAmount ?? 0.0) - ($oldStart ?? 0.0)) > 0.001) {
            $lines[] = 'Already saved: ' . $money($oldStart ?? 0.0) . ' → ' . $money($startAmount ?? 0.0);
        }

        $changed = $changed || $titleChanged || $startDateChanged || $targetDate !== $oldDate || abs(($startAmount ?? 0.0) - ($oldStart ?? 0.0)) > 0.001;

        if (!$changed && $current) {
            throw new InvalidArgumentException('nothing to change: values equal the current goal');
        }

        if (!$current) {
            $lines[] = 'This goal is paused; saving resumes it.';
        }

        return [
            'payload' => [
                'id' => (int) $budget->id,
                'title' => $title,
                'title_changed' => $titleChanged,
                'amount' => $amount,
                'tag_ids' => $tagIds,
                'start_date' => $startDateChanged ? $startDate : null,
                'target_date' => $targetDate,
                'start_amount' => $startAmount,
            ],
            'preview' => implode("\n", $lines),
        ];
    }

    private function goalAmount(mixed $raw, string $field, float $min): float
    {
        if (!is_numeric($raw) || (float) $raw < $min || (float) $raw > 99_999_999.99) {
            throw new InvalidArgumentException($min > 0 ? "{$field} must be a positive number" : "{$field} must be zero or more");
        }

        return round((float) $raw, 2);
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareBudgetState(User $user, array $args, string $op): array
    {
        $budget = $this->findBudget($user, $args['id'] ?? null);
        $current = $budget->periods->first(fn (BudgetPeriod $p) => $p->ends_at === null);
        $base = $current ?? $budget->periods->sortByDesc(fn (BudgetPeriod $p) => $p->starts_at?->toDateString())->first();
        $label = $base ? $this->budgetLabel($budget, $base) : ($budget->title ?: 'Budget #' . $budget->id);
        $noun = $budget->isGoal() ? 'savings goal' : 'budget';
        $terms = match (true) {
            !$base => '',
            $budget->isGoal() => 'target ' . UserFormatter::formatMoney($user, (float) $base->amount),
            default => UserFormatter::formatMoney($user, (float) $base->amount) . ' / ' . $base->length->value,
        };

        if ($op === 'pause' && !$current) {
            throw new InvalidArgumentException('budget is already paused');
        }

        if ($op === 'resume' && $current) {
            throw new InvalidArgumentException('budget is already active');
        }

        if ($op === 'resume' && !$base) {
            throw new InvalidArgumentException('budget has no periods to resume');
        }

        $preview = match ($op) {
            'pause' => $budget->isGoal()
                ? "Pause savings goal “{$label}” ({$terms}).\nSaved progress is kept. You can resume it later."
                : "Pause budget “{$label}” ({$terms}).\nTracking stops today; history is kept. You can resume it later.",
            'resume' => $budget->isGoal()
                ? "Resume savings goal “{$label}” ({$terms}).\nTags: " . $this->tagLabels($user, $this->periodTagIds($base))
                : "Resume budget “{$label}” ({$terms}) from today.\n" . ($base->scope ? 'Scope: ' . BudgetScope::label($base->scope) : 'Tags: ' . $this->tagLabels($user, $this->periodTagIds($base))),
            default => "Delete {$noun} “{$label}”" . ($terms !== '' ? " ({$terms})" : '') . " and all its history.\nThis can't be undone (pause keeps history instead).",
        };

        return ['payload' => ['id' => (int) $budget->id], 'preview' => $preview];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, message: string, summary: string}
     */
    private function applyBudget(User $user, string $action, array $payload): array
    {
        $budget = $user->budgets()->with('periods.tags')->find((int) ($payload['id'] ?? 0));

        if (!$budget) {
            return ['ok' => false, 'message' => 'That budget no longer exists.', 'summary' => 'Budget to change no longer exists.'];
        }
        $label = $budget->title ?: ('Budget #' . $budget->id);
        $noun = $budget->isGoal() ? 'Savings goal' : 'Budget';

        switch ($action) {
            case 'update_budget':
                if ($budget->isGoal()) {
                    $data = [
                        'amount' => (float) $payload['amount'],
                        'tag_ids' => array_map('intval', (array) ($payload['tag_ids'] ?? [])),
                        'target_date' => $payload['target_date'] ?? null,
                        'start_amount' => isset($payload['start_amount']) ? (float) $payload['start_amount'] : null,
                    ];

                    if (!empty($payload['start_date'])) {
                        $data['start_date'] = (string) $payload['start_date'];
                    }

                    if (!empty($payload['expanded']) && is_array($payload['goal_config'] ?? null)) {
                        $data['goal_config'] = $payload['goal_config'];
                    }

                    if (!empty($payload['title_changed'])) {
                        $data['title'] = $payload['title'] ?? null;
                    }
                    $budget = $this->updateBudget->execute($user, $budget, $data);
                    $label = $budget->title ?: ('Goal #' . $budget->id);

                    return ['ok' => true, 'message' => '✅ Savings goal updated: ' . $label, 'summary' => 'Savings goal updated via agent confirm.'];
                }
                $data = [
                    'amount' => (float) $payload['amount'],
                    'length' => BudgetLength::from((string) $payload['length'])->value,
                    'tag_ids' => array_map('intval', (array) ($payload['tag_ids'] ?? [])),
                    'start_date' => $payload['start_date'] ?? null,
                    'align_to_calendar' => (bool) ($payload['align_to_calendar'] ?? false),
                ];

                if (!empty($payload['scope_present'])) {
                    $data['scope'] = $payload['scope'] ?? null;
                }

                if (!empty($payload['title_changed'])) {
                    $data['title'] = $payload['title'] ?? null;
                }
                $budget = $this->updateBudget->execute($user, $budget, $data);
                $label = $budget->title ?: ('Budget #' . $budget->id);

                return ['ok' => true, 'message' => '✅ Budget updated: ' . $label, 'summary' => 'Budget updated via agent confirm.'];

            case 'pause_budget':
                $this->pauseBudget->execute($user, $budget);

                return ['ok' => true, 'message' => "⏸ {$noun} paused: " . $label, 'summary' => "{$noun} paused via agent confirm."];

            case 'resume_budget':
                $this->resumeBudget->execute($user, $budget);

                return ['ok' => true, 'message' => "▶️ {$noun} resumed: " . $label, 'summary' => "{$noun} resumed via agent confirm."];

            default:
                $this->deleteBudget->execute($user, $budget);

                return ['ok' => true, 'message' => "🗑 {$noun} deleted: " . $label, 'summary' => "{$noun} deleted via agent confirm."];
        }
    }

    // ---------------------------------------------------------------------
    // Recurring writes
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareCreateRecurring(User $user, array $args): array
    {
        $amount = $this->signedAmount($args['amount'] ?? null);
        $frequency = $this->frequency($args['frequency'] ?? null);
        $today = PeriodRange::today($user);
        $startsAt = $this->dateArg($args['starts_at'] ?? null, 'starts_at') ?? $today->toDateString();
        $endsAt = $this->dateArg($args['ends_at'] ?? null, 'ends_at');

        if ($endsAt !== null && $endsAt < $startsAt) {
            throw new InvalidArgumentException('ends_at must be on or after starts_at');
        }
        $note = is_string($args['note'] ?? null) ? mb_substr(trim($args['note']), 0, 255) : '';
        $tagIds = $this->ownedTagIds($user, $args['tag_ids'] ?? []);
        $typed = $this->recurringTypeFromArgs($user, $args);

        $lines = [
            'Create recurring rule:',
            UserFormatter::formatMoney($user, $amount) . ' · ' . $frequency . ' · from ' . $startsAt . ($endsAt ? ' until ' . $endsAt : ''),
        ];

        if ($typed['line'] !== null) {
            $lines[] = 'Type: ' . $typed['line'];
        }

        if ($note !== '') {
            $lines[] = 'Note: ' . $note;
        }
        $lines[] = 'Tags: ' . ($tagIds !== [] ? $this->tagLabels($user, $tagIds) : '—');

        if ($startsAt < $today->toDateString()) {
            $missed = $this->countOccurrences(RecurringFrequency::from($frequency), $startsAt, $endsAt, $today->subDay()->toDateString());
            $lines[] = "⚠️ Start is in the past: {$missed} past occurrence(s) will be added automatically by the next daily run.";
        } else {
            $lines[] = 'First transaction: ' . $startsAt . ($startsAt === $today->toDateString() ? ' (added by the next daily run)' : '');
        }

        return [
            'payload' => [
                'amount' => $amount,
                'frequency' => $frequency,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'note' => $note !== '' ? $note : null,
                'tag_ids' => $tagIds,
                ...($typed['payload'] ?? []),
            ],
            'preview' => implode("\n", $lines),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareUpdateRecurring(User $user, array $args): array
    {
        $rule = $this->findRule($user, $args['id'] ?? null);
        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);
        $changes = [];
        $lines = ['Update recurring rule “' . $this->ruleLabel($user, $rule) . '”:'];

        if (array_key_exists('amount', $args) && $args['amount'] !== null) {
            $amount = $this->signedAmount($args['amount']);

            if (abs($amount - (float) $rule->amount) > 0.001) {
                $changes['amount'] = $amount;
                $lines[] = 'Amount: ' . $money((float) $rule->amount) . ' → ' . $money($amount);
            }
        }

        if (isset($args['frequency'])) {
            $frequency = $this->frequency($args['frequency']);

            if ($frequency !== $rule->frequency->value) {
                $changes['frequency'] = $frequency;
                $lines[] = "Frequency: {$rule->frequency->value} → {$frequency}";
            }
        }
        $startsAt = $this->dateArg($args['starts_at'] ?? null, 'starts_at');

        if ($startsAt !== null && $startsAt !== $rule->starts_at->toDateString()) {
            $changes['starts_at'] = $startsAt;
            $lines[] = 'Start: ' . $rule->starts_at->toDateString() . ' → ' . $startsAt;
        }

        if (filter_var($args['clear_ends_at'] ?? false, FILTER_VALIDATE_BOOL)) {
            if ($rule->ends_at) {
                $changes['ends_at'] = null;
                $lines[] = 'End date: ' . $rule->ends_at->toDateString() . ' → none';
            }
        } else {
            $endsAt = $this->dateArg($args['ends_at'] ?? null, 'ends_at');

            if ($endsAt !== null && $endsAt !== $rule->ends_at?->toDateString()) {
                $changes['ends_at'] = $endsAt;
                $lines[] = 'End date: ' . ($rule->ends_at?->toDateString() ?? 'none') . ' → ' . $endsAt;
            }
        }
        $effectiveStart = $changes['starts_at'] ?? $rule->starts_at->toDateString();
        $effectiveEnd = array_key_exists('ends_at', $changes) ? $changes['ends_at'] : $rule->ends_at?->toDateString();

        if ($effectiveEnd !== null && $effectiveEnd < $effectiveStart) {
            throw new InvalidArgumentException('ends_at must be on or after starts_at');
        }

        if (array_key_exists('note', $args) && is_string($args['note'])) {
            $note = mb_substr(trim($args['note']), 0, 255);

            if ($note !== (string) ($rule->note ?? '')) {
                $changes['note'] = $note !== '' ? $note : null;
                $lines[] = 'Note: ' . ($rule->note ?: '—') . ' → ' . ($note !== '' ? $note : '—');
            }
        }

        if (is_array($args['tag_ids'] ?? null)) {
            $current = $rule->tags->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $kept = array_values(array_intersect(array_map('intval', array_filter($args['tag_ids'], 'is_numeric')), $current));
            $new = array_values(array_unique(array_merge($this->ownedTagIds($user, $args['tag_ids']), $kept)));
            sort($new);

            if ($new !== $current) {
                $changes['tags'] = $new;
                $lines[] = 'Tags: ' . ($current ? $this->tagLabels($user, $current) : '—') . ' → ' . ($new ? $this->tagLabels($user, $new) : '—');
            }
        }

        if (array_key_exists('transaction_type_id', $args) || array_key_exists('data', $args)) {
            $typed = $this->recurringTypeFromArgs($user, $args, $rule);

            if ($typed['changed']) {
                $changes = [...$changes, ...$typed['payload']];
                $lines[] = 'Type: ' . ($typed['from'] ?? '—') . ' → ' . ($typed['line'] ?? '—');
            }
        }

        if ($changes === []) {
            throw new InvalidArgumentException('nothing to change: values equal the current rule');
        }

        if (isset($changes['starts_at']) || isset($changes['frequency'])) {
            $lines[] = 'Next transaction: ' . $this->nextRunAfterUpdate($user, $rule, $changes);
        }

        return ['payload' => ['id' => (int) $rule->id, 'changes' => $changes], 'preview' => implode("\n", $lines)];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareRecurringState(User $user, array $args, string $op): array
    {
        $rule = $this->findRule($user, $args['id'] ?? null);
        $label = $this->ruleLabel($user, $rule);
        $terms = UserFormatter::formatMoney($user, (float) $rule->amount) . ' · ' . $rule->frequency->value;

        if ($op === 'pause' && !$rule->active) {
            throw new InvalidArgumentException('rule is already paused');
        }

        if ($op === 'resume' && $rule->active) {
            throw new InvalidArgumentException('rule is already active');
        }

        $preview = match ($op) {
            'pause' => "Pause recurring rule “{$label}” ({$terms}).\nNo transactions are added while paused.",
            'resume' => "Resume recurring rule “{$label}” ({$terms}).\nNext transaction: "
                . $rule->frequency->firstOnOrAfter($rule->starts_at, $user->nowInTimezone())->toDateString()
                . ' (dates missed while paused are not added).',
            default => "Delete recurring rule “{$label}” ({$terms}).\nTransactions it already added stay.",
        };

        return ['payload' => ['id' => (int) $rule->id], 'preview' => $preview];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, message: string, summary: string}
     */
    private function applyRecurring(User $user, string $action, array $payload): array
    {
        if ($action === 'create_recurring') {
            $endsAt = $payload['ends_at'] ?? null;
            $create = array_filter([
                'amount' => (float) $payload['amount'],
                'frequency' => RecurringFrequency::from((string) $payload['frequency'])->value,
                'starts_at' => (string) $payload['starts_at'],
                'ends_at' => is_string($endsAt) ? $endsAt : null,
                'note' => $payload['note'] ?? null,
                'tags' => $this->ownedTagIds($user, $payload['tag_ids'] ?? []),
            ], fn ($v, $k) => $k !== 'ends_at' || $v !== null, ARRAY_FILTER_USE_BOTH);

            if (array_key_exists('transaction_type_id', $payload)) {
                $create['transaction_type_id'] = $payload['transaction_type_id'];
                $create['data'] = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            }
            $rule = $this->createRecurring->execute($user, $create);

            return ['ok' => true, 'message' => '✅ Recurring rule created: ' . $this->ruleLabel($user, $rule), 'summary' => 'Recurring rule created via agent confirm.'];
        }

        $rule = $user->recurringTransactions()->with('tags')->find((int) ($payload['id'] ?? 0));

        if (!$rule) {
            return ['ok' => false, 'message' => 'That recurring rule no longer exists.', 'summary' => 'Recurring rule to change no longer exists.'];
        }
        $label = $this->ruleLabel($user, $rule);

        switch ($action) {
            case 'update_recurring':
                $changes = is_array($payload['changes'] ?? null) ? $payload['changes'] : [];
                $allowed = array_intersect_key($changes, array_flip(['amount', 'frequency', 'starts_at', 'ends_at', 'note', 'tags', 'transaction_type_id', 'data']));

                if (isset($allowed['frequency'])) {
                    $allowed['frequency'] = RecurringFrequency::from((string) $allowed['frequency'])->value;
                }
                $rule = $this->updateRecurring->execute($user, $rule, $allowed);

                return ['ok' => true, 'message' => '✅ Recurring rule updated: ' . $this->ruleLabel($user, $rule), 'summary' => 'Recurring rule updated via agent confirm.'];

            case 'pause_recurring':
                $this->updateRecurring->execute($user, $rule, ['active' => false]);

                return ['ok' => true, 'message' => '⏸ Recurring rule paused: ' . $label, 'summary' => 'Recurring rule paused via agent confirm.'];

            case 'resume_recurring':
                $rule = $this->updateRecurring->execute($user, $rule, ['active' => true]);

                return ['ok' => true, 'message' => '▶️ Recurring rule resumed: ' . $label . ' · next ' . $rule->next_run_at?->toDateString(), 'summary' => 'Recurring rule resumed via agent confirm.'];

            default:
                $this->deleteRecurring->execute($user, $rule);

                return ['ok' => true, 'message' => '🗑 Recurring rule deleted: ' . $label, 'summary' => 'Recurring rule deleted via agent confirm.'];
        }
    }

    // ---------------------------------------------------------------------
    // Support
    // ---------------------------------------------------------------------

    /**
     * $args['source'] is set by the transport (telegram | web), not by the model.
     *
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareSupportTicket(User $user, array $args): array
    {
        $message = trim(mb_substr((string) ($args['message'] ?? ''), 0, CreateSupportTicketAction::BODY_MAX));

        if ($message === '') {
            throw new InvalidArgumentException('message is required: describe the problem');
        }
        $subject = trim(mb_substr((string) ($args['subject'] ?? ''), 0, CreateSupportTicketAction::SUBJECT_MAX));

        if ($subject === '') {
            $subject = CreateSupportTicketAction::subjectFrom($message);
        }
        $source = ($args['source'] ?? null) === SupportTicket::SOURCE_TELEGRAM ? SupportTicket::SOURCE_TELEGRAM : SupportTicket::SOURCE_WEB;

        try {
            $this->createSupportTicket->ensureAllowed($user);
        } catch (SupportRateLimitException $e) {
            throw new InvalidArgumentException($e->getMessage());
        }

        return [
            'payload' => ['subject' => $subject, 'message' => $message, 'source' => $source],
            'preview' => "Send a support request to the FundsFlow team.\nSubject: {$subject}\n\n" . mb_strimwidth($message, 0, 700, '…')
                . "\n\nThe reply comes " . ($source === SupportTicket::SOURCE_TELEGRAM ? 'here in Telegram' : 'in Settings → Support') . '.',
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, message: string, summary: string}
     */
    private function applySupportTicket(User $user, array $payload): array
    {
        try {
            $ticket = $this->createSupportTicket->execute(
                $user,
                (string) ($payload['message'] ?? ''),
                (string) ($payload['subject'] ?? ''),
                (string) ($payload['source'] ?? SupportTicket::SOURCE_WEB),
                null,
                ($payload['source'] ?? null) === SupportTicket::SOURCE_TELEGRAM ? 'Telegram assistant' : 'Web assistant',
            );
        } catch (SupportRateLimitException $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'summary' => 'Support request not sent (rate limit).'];
        }

        return [
            'ok' => true,
            'message' => "✅ Support request #{$ticket->id} sent. You'll get the reply in Telegram (if linked) and in Settings → Support.",
            'summary' => "Support request #{$ticket->id} sent via agent confirm.",
        ];
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function findBudget(User $user, mixed $id): Budget
    {
        $budget = is_numeric($id) ? $user->budgets()->with('periods.tags')->find((int) $id) : null;

        if (!$budget) {
            throw new InvalidArgumentException('budget not found (use list_budgets or budget_status for ids)');
        }
        $budget->periods->each(fn (BudgetPeriod $p) => $p->setRelation('budget', $budget));

        return $budget;
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, line: ?string, from: ?string, changed: bool, transaction_type_id?: ?int, data?: ?array}
     */
    private function recurringTypeFromArgs(User $user, array $args, ?RecurringTransaction $current = null): array
    {
        $from = RecurringTypeData::typeLine($current);

        if (!array_key_exists('transaction_type_id', $args) && !array_key_exists('data', $args)) {
            return ['payload' => [], 'line' => null, 'from' => $from, 'changed' => false];
        }

        $id = $args['transaction_type_id'] ?? ($current?->transaction_type_id);

        if ($id === null || $id === '') {
            $changed = $current !== null && $current->transaction_type_id !== null;

            return [
                'payload' => ['transaction_type_id' => null, 'data' => null],
                'line' => null,
                'from' => $from,
                'changed' => $changed,
                'transaction_type_id' => null,
                'data' => null,
            ];
        }

        $type = TransactionTypeData::ownType($user, (int) $id);
        $data = is_array($args['data'] ?? null) ? $args['data'] : ($current?->data ?? []);
        $lineParts = [trim($type->emoji . ' ' . $type->name)];
        $service = trim((string) ($data['service'] ?? ''));

        if ($service !== '') {
            $lineParts[] = $service;
        }
        $line = implode(' · ', array_filter($lineParts));
        $sameId = $current && (int) $current->transaction_type_id === (int) $type->id;
        $sameData = $current && ($current->data ?? []) == $data;
        $changed = !$sameId || !$sameData || $current === null;

        return [
            'payload' => [
                'transaction_type_id' => (int) $type->id,
                'data' => $data,
            ],
            'line' => $line,
            'from' => $from,
            'changed' => $current === null ? true : ($changed),
            'transaction_type_id' => (int) $type->id,
            'data' => $data,
        ];
    }

    private function findRule(User $user, mixed $id): RecurringTransaction
    {
        $rule = is_numeric($id) ? $user->recurringTransactions()->with(['tags', 'transactionType'])->find((int) $id) : null;

        if (!$rule) {
            throw new InvalidArgumentException('recurring rule not found (use list_recurring for ids)');
        }

        return $rule;
    }

    private function budgetLabel(Budget $budget, BudgetPeriod $period): string
    {
        return $budget->label($period);
    }

    private function ruleLabel(User $user, RecurringTransaction $rule): string
    {
        $rule->loadMissing(['tags', 'transactionType']);
        $service = trim((string) (($rule->data ?? [])['service'] ?? ''));
        $name = $service
            ?: trim((string) ($rule->note ?? ''))
            ?: $rule->tags->map(fn (Tag $t) => trim($t->emoji . ' ' . $t->title))->filter()->implode(', ')
            ?: 'Rule #' . $rule->id;

        return $name . ' (' . UserFormatter::formatMoney($user, (float) $rule->amount) . ' ' . $rule->frequency->value . ')';
    }

    /**
     * @return list<int>
     */
    private function periodTagIds(BudgetPeriod $period): array
    {
        return $period->tags->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    private function signedAmount(mixed $raw): float
    {
        if (!is_numeric($raw) || abs((float) $raw) < 0.005) {
            throw new InvalidArgumentException('amount must be a non-zero number (negative = expense, positive = income)');
        }

        if (abs((float) $raw) > 1e12) {
            throw new InvalidArgumentException('amount is too large');
        }

        return round((float) $raw, 2);
    }

    private function frequency(mixed $raw): string
    {
        if (!is_string($raw) || !in_array($raw, self::FREQUENCIES, true)) {
            throw new InvalidArgumentException('frequency must be daily|weekly|monthly|yearly');
        }

        return $raw;
    }

    private function countOccurrences(RecurringFrequency $frequency, string $startsAt, ?string $endsAt, string $until): int
    {
        $anchor = CarbonImmutable::parse($startsAt);
        $limit = $endsAt !== null && $endsAt < $until ? $endsAt : $until;
        $n = 0;

        while ($n < 1000 && $frequency->occurrence($anchor, $n)->toDateString() <= $limit) {
            $n++;
        }

        return $n;
    }

    /**
     * Mirrors UpdateRecurringTransactionAction's next_run_at rule (for the preview only).
     *
     * @param array<string, mixed> $changes
     */
    private function nextRunAfterUpdate(User $user, RecurringTransaction $rule, array $changes): string
    {
        $startsAt = CarbonImmutable::parse($changes['starts_at'] ?? $rule->starts_at->toDateString());
        $frequency = isset($changes['frequency']) ? RecurringFrequency::from($changes['frequency']) : $rule->frequency;
        $neverRan = $rule->next_run_at->toDateString() === $rule->starts_at->toDateString();

        return $neverRan
            ? $startsAt->toDateString()
            : $frequency->firstOnOrAfter($startsAt, $user->nowInTimezone())->toDateString();
    }

    /**
     * @param iterable<Transaction> $all
     * @return Collection<int, Transaction>
     */
    private function between(iterable $all, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $a = $from->toDateString();
        $b = $to->toDateString();

        // Totals and tag breakdowns: transfers between accounts are neither income nor expense
        // (flow rows already turn categorised fees into expenses).
        return collect($all)->filter(function (Transaction $tx) use ($a, $b): bool {
            $d = $tx->at?->format('Y-m-d');

            return $d !== null && $d >= $a && $d <= $b;
        })->values();
    }

    /**
     * @param Collection<int, Transaction> $txs
     * @return array{income: float, expenses: float, net: float, income_formatted: string, expenses_formatted: string, net_formatted: string, transaction_count: int}
     */
    private function totals(User $user, Collection $txs): array
    {
        $income = round((float) $txs->filter(fn (Transaction $tx) => $tx->amount > 0)->sum('amount'), 2);
        $expenses = round((float) $txs->filter(fn (Transaction $tx) => $tx->amount < 0)->sum('amount'), 2);

        return [
            'income' => $income,
            'income_formatted' => UserFormatter::formatMoney($user, $income),
            'expenses' => $expenses,
            'expenses_formatted' => UserFormatter::formatMoney($user, $expenses),
            'net' => round($income + $expenses, 2),
            'net_formatted' => UserFormatter::formatMoney($user, $income + $expenses),
            'transaction_count' => $txs->count(),
        ];
    }

    /**
     * @return array{delta: float, delta_formatted: string, percent: null|int}
     */
    private function change(User $user, float $now, float $was): array
    {
        $delta = round($now - $was, 2);

        return [
            'delta' => $delta,
            'delta_formatted' => ($delta >= 0 ? '+' : '') . UserFormatter::formatMoney($user, $delta),
            'percent' => abs($was) > 0.005 ? (int) round($delta / abs($was) * 100) : null,
        ];
    }

    /**
     * Expenses per top-level tag, each including its child tags; a transaction counts once per top-level tag.
     *
     * @param Collection<int, Transaction> $txs
     * @return array<int|string, array{id: null|int, label: string, amount: float}>
     */
    private function expenseByTag(TagTree $tree, Collection $txs): array
    {
        // Split parts per tag; categorised transfer fees count for their category (AgentFlow).
        $accounts = $txs->isEmpty() ? [] : AgentFlow::accountIds(User::query()->findOrFail($txs->first()->user_id));

        return array_map(
            static fn (array $row): array => ['id' => $row['id'], 'label' => $row['label'], 'amount' => $row['amount']],
            AgentFlow::byRootTag($tree, $txs, $accounts),
        );
    }

    /**
     * Edit an expanded goal (runway, streak, debt, savings_rate): goal_config keys, title, tags, and for debt
     * the amount and deadline.
     *
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareUpdateExpandedGoal(User $user, Budget $budget, BudgetPeriod $base, ?BudgetPeriod $current, array $args): array
    {
        $kind = $budget->goalType();
        $label = $this->budgetLabel($budget, $base);
        $oldConfig = $kind->normalizeConfig([], is_array($budget->goal_config) ? $budget->goal_config : []) ?? [];
        $input = is_array($args['goal_config'] ?? null) ? $args['goal_config'] : [];

        // Allow headline targets passed flat (target_months, target_days, daily_limit, target_rate, initial_paid).
        foreach (array_keys($kind->configDefaults()) as $key) {
            if (array_key_exists($key, $args) && is_numeric($args[$key])) {
                $input[$key] = $args[$key];
            }
        }
        $config = $kind->normalizeConfig($input, $oldConfig) ?? [];
        $amount = (float) $base->amount;
        $amountChanged = false;

        if ($kind === GoalType::Debt && array_key_exists('amount', $args) && is_numeric($args['amount'])) {
            $amount = $this->goalAmount($args['amount'], 'amount', 0.01);
            $amountChanged = abs($amount - (float) $base->amount) > 0.001;
        }

        $baseTagIds = $this->periodTagIds($base);
        $tagIds = $baseTagIds;

        if (is_array($args['tag_ids'] ?? null) && $kind !== GoalType::SavingsRate) {
            $owned = $this->ownedTagIds($user, $args['tag_ids']);
            $kept = array_values(array_intersect(array_map('intval', array_filter($args['tag_ids'], 'is_numeric')), $baseTagIds));
            $tagIds = array_values(array_unique(array_merge($owned, $kept)));

            if ($tagIds === [] && $kind->requiresTags()) {
                throw new InvalidArgumentException('tag_ids must contain at least one of the user\'s tags');
            }
        }

        $title = $budget->title;
        $titleChanged = false;

        if (array_key_exists('title', $args) && is_string($args['title'])) {
            $new = mb_substr(trim($args['title']), 0, 255);
            $title = $new === '' ? null : $new;
            $titleChanged = $title !== $budget->title;
        }

        $oldDate = $budget->target_date?->toDateString();
        $targetDate = $oldDate;

        if ($kind === GoalType::Debt) {
            if (filter_var($args['clear_target_date'] ?? false, FILTER_VALIDATE_BOOL)) {
                $targetDate = null;
            } elseif (isset($args['target_date'])) {
                $targetDate = $this->dateArg($args['target_date'], 'target_date');
            }
        }

        $sortedTags = $tagIds;
        $sortedBase = $baseTagIds;
        sort($sortedTags);
        sort($sortedBase);
        $changed = $config != $oldConfig || $amountChanged || $sortedTags !== $sortedBase || $titleChanged || $targetDate !== $oldDate;

        if (!$changed && $current) {
            throw new InvalidArgumentException('nothing to change: values equal the current goal');
        }

        $lines = ['Update ' . strtolower($kind->label()) . " goal “{$label}”:"];

        if ($titleChanged) {
            $lines[] = 'Title: ' . ($budget->title ?: '—') . ' → ' . ($title ?: '—');
        }
        $lines[] = ($config != $oldConfig || $amountChanged ? 'Now: ' : '') . AgentToolExecutor::goalConfigText($user, $kind, $config, $amount);

        if ($config != $oldConfig || $amountChanged) {
            $lines[] = 'Was: ' . AgentToolExecutor::goalConfigText($user, $kind, $oldConfig, (float) $base->amount);
        }

        if ($sortedTags !== $sortedBase) {
            $lines[] = 'Tags: ' . ($baseTagIds ? $this->tagLabels($user, $baseTagIds) : '—') . ' → ' . ($tagIds ? $this->tagLabels($user, $tagIds) : '—');
        }

        if ($targetDate !== $oldDate) {
            $fmt = fn (?string $d): string => $d ? UserFormatter::formatDate($user, $d) : '—';
            $lines[] = 'Deadline: ' . $fmt($oldDate) . ' → ' . $fmt($targetDate);
        }

        if (!$current) {
            $lines[] = 'This goal is paused; saving resumes it.';
        }

        return [
            'payload' => [
                'id' => (int) $budget->id,
                'expanded' => true,
                'title' => $title,
                'title_changed' => $titleChanged,
                'amount' => $amount,
                'tag_ids' => $tagIds,
                'goal_config' => $config,
                'target_date' => $targetDate,
            ],
            'preview' => implode("\n", $lines),
        ];
    }

    /**
     * Long-term memory: remember (the user asked to remember something) and note_guess (a pattern noticed).
     * Saved right away; the user can review or remove notes in Settings → Assistant memory.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function memory(User $user, string $name, array $args): array
    {
        $writer = app(MemoryWriter::class);
        $body = is_string($args['text'] ?? null) ? $args['text'] : '';

        if (!$writer->ready()) {
            return ['saved' => false, 'reason' => 'Memory is not available.'];
        }

        try {
            $memory = $name === 'remember' ? $writer->state($user, $body) : $writer->guess($user, $body);
        } catch (ValidationException $e) {
            return ['saved' => false, 'reason' => (string) collect($e->errors())->flatten()->first()];
        }

        return ['saved' => true, 'kind' => $memory->kind, 'text' => $memory->body];
    }
}
