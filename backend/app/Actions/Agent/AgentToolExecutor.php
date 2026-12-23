<?php

namespace App\Actions\Agent;

use App\Actions\Budgets\CreateBudgetAction;
use App\Actions\Budgets\ListBudgetsAction;
use App\Actions\Metrics\MetricTrackers;
use App\Actions\RecurringTransactions\ListRecurringTransactionsAction;
use App\Actions\Tags\CreateTagAction;
use App\Actions\Tags\ListTagsAction;
use App\Actions\Tags\UpdateTagAction;
use App\Actions\Transactions\CreateTransactionAction;
use App\Actions\Transactions\DeleteTransactionAction;
use App\Actions\Transactions\ListTransactionsAction;
use App\Actions\Transactions\UpdateTransactionAction;
use App\Channels\Telegram\TelegramSupport;
use App\Enums\BudgetLength;
use App\Enums\GoalType;
use App\Enums\TransactionSource;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use App\Support\AgentFlow;
use App\Support\Currency\NbuRates;
use App\Support\PeriodRange;
use App\Support\TagSplits;
use App\Support\TagTree;
use App\Support\TransactionLocation;
use App\Support\TransactionTypeData;
use App\Support\TransferData;
use App\Support\UserFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transport-agnostic agent tools: shared tool schemas, read tools, validation of
 * staged mutations (payload + preview text), and applying a confirmed mutation.
 * Transports (Telegram, web) decide how results, previews and confirmations are shown.
 */
class AgentToolExecutor
{
    /** Tools that stage a Confirm/Cancel preview instead of acting right away. */
    public const STAGING_TOOLS = [
        'create_tags',
        'rename_tags',
        'create_transaction',
        'update_transaction',
        'delete_transaction',
        'create_budget',
        ...AgentPlanningTools::STAGING_TOOLS,
    ];

    public const MAX_RECENT = 20;

    public const MAX_TRANSACTIONS_PAGE = 50;

    public const DEFAULT_TAG_EMOJI = '🏷';

    public function __construct(
        private readonly ListTagsAction $listTags,
        private readonly ListTransactionsAction $listTransactions,
        private readonly ListBudgetsAction $listBudgets,
        private readonly ListRecurringTransactionsAction $listRecurring,
        private readonly CreateTransactionAction $createTransaction,
        private readonly UpdateTransactionAction $updateTransaction,
        private readonly DeleteTransactionAction $deleteTransaction,
        private readonly CreateBudgetAction $createBudget,
        private readonly CreateTagAction $createTag,
        private readonly UpdateTagAction $updateTag,
        /** Budgets status/edits, recurring rules, upcoming charges, period comparison. */
        public readonly AgentPlanningTools $planning,
        private readonly AgentTypeFields $typeFields,
    ) {}

    /**
     * Schema for a tool whose name, description and parameters are the same on every transport.
     *
     * @return array<string, mixed>
     */
    public function definition(string $name): array
    {
        return match ($name) {
            'get_me' => self::fn('get_me', 'Return the linked FundsFlow user preferences (timezone, money format) and today\'s date in their timezone.', [
                'type' => 'object',
                'properties' => (object) [],
            ]),
            'list_tags' => self::fn('list_tags', 'List tags for the account (id, emoji, title, parent_id). By default only active tags. include_archived=true also lists archived ones (archived=true); those stay on old transactions but are not for new ones.', [
                'type' => 'object',
                'properties' => ['include_archived' => ['type' => 'boolean']],
            ]),
            'list_transactions' => self::fn('list_transactions', 'List transactions with optional filters (newest first). Caps at 50 rows.', [
                'type' => 'object',
                'properties' => [
                    'from' => ['type' => 'string', 'description' => 'Start date YYYY-MM-DD inclusive'],
                    'to' => ['type' => 'string', 'description' => 'End date YYYY-MM-DD inclusive'],
                    'tag_id' => ['type' => 'integer', 'description' => 'Filter by tag id (a parent tag includes its child tags)'],
                    'note_contains' => ['type' => 'string', 'description' => 'Case-insensitive note substring'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_TRANSACTIONS_PAGE],
                ],
            ]),
            'list_budgets' => self::fn('list_budgets', 'List active budgets: spending limits (type limit: the current period with its dates, limit, spent, left, percent rounded down, days left, schedule) and savings goals (type goal: saved of target, remaining, percent, deadline, status completed|on_track|behind|in_progress).', [
                'type' => 'object',
                'properties' => (object) [],
            ]),
            'list_recurring' => self::fn('list_recurring', 'List recurring transaction rules.', [
                'type' => 'object',
                'properties' => (object) [],
            ]),
            'period_summary' => self::fn('period_summary', 'Income, expenses, net, and top expense tags (top-level tags, child tags included) for a calendar month (user timezone).', [
                'type' => 'object',
                'properties' => [
                    'month' => ['type' => 'string', 'description' => 'YYYY-MM; default current month in user timezone'],
                ],
            ]),
            'convert_currency' => self::fn('convert_currency', 'Convert a foreign-currency amount to UAH at the official NBU (National Bank of Ukraine) rate for a date. Use whenever the user says an amount is in another currency ("і це 2200 доларів", "it was $50", "€30"). Returns uah (sign kept), rate, rate_date and note_suffix to append to the note.', [
                'type' => 'object',
                'properties' => [
                    'amount' => ['type' => 'number', 'description' => 'Amount in the foreign currency; keep the sign (negative = expense)'],
                    'currency' => ['type' => 'string', 'description' => 'ISO code (USD, EUR, PLN…) or the word/symbol the user used'],
                    'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD of the transaction; default today'],
                ],
                'required' => ['amount', 'currency'],
            ]),
            'ask_user' => self::fn('ask_user', 'Ask the user a clarifying question and stop. Optional English suggested replies as inline buttons. Button labels must be English.', [
                'type' => 'object',
                'properties' => [
                    'question' => ['type' => 'string', 'description' => 'Question text (may match user language)'],
                    'suggestions' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Up to 6 short English suggested replies',
                    ],
                ],
                'required' => ['question'],
            ]),
            'create_tags' => self::fn('create_tags', 'Propose creating one or more tags. Stages a Confirm/Cancel UI; does not create until the user confirms.', [
                'type' => 'object',
                'properties' => [
                    'titles' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => '1–10 tag titles to create',
                    ],
                ],
                'required' => ['titles'],
            ]),
            'rename_tags' => self::fn('rename_tags', 'Propose renaming tags. Stages Confirm/Cancel. Use tag ids from list_tags / last_list; do not invent ids.', [
                'type' => 'object',
                'properties' => [
                    'proposals' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer'],
                                'before' => ['type' => 'string'],
                                'after' => ['type' => 'string'],
                            ],
                            'required' => ['id', 'after'],
                        ],
                    ],
                ],
                'required' => ['proposals'],
            ]),
            'create_transaction' => self::fn('create_transaction', 'Propose creating a transaction. Stages Confirm/Cancel. Amount signed: negative=expense, positive=income (may be omitted when the type fills it from fields). Date YYYY-MM-DD. Money moved between two of the user\'s own accounts (card → cash, card → savings) is a transfer: kind "transfer", a positive amount, from_tag_id and to_tag_id (account tags, role "account" in list_tags), no tag_ids or type; it is not income or an expense. One expense split across several categories: splits [{tag_id, amount}]. A transfer may have a fee (and its category fee_tag_id) and a different received_amount (exchange). location pins where it happened.', [
                'type' => 'object',
                'properties' => [
                    'amount' => ['type' => 'number'],
                    'at' => ['type' => 'string', 'description' => 'YYYY-MM-DD; default today'],
                    'note' => ['type' => 'string'],
                    'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ...self::transferToolPropertiesPublic(),
                    ...self::extrasToolProperties(),
                    ...AgentTypeFields::toolProperties(),
                ],
            ]),
            'update_transaction' => self::fn('update_transaction', 'Propose updating a transaction by id. Stages Confirm/Cancel. A transfer (kind "transfer") takes at, note, a positive amount, from_tag_id, to_tag_id. kind "transfer" + from_tag_id/to_tag_id turns a row into a transfer; kind "standard" + a signed amount turns a transfer back into income/expense.', [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'amount' => ['type' => 'number'],
                    'at' => ['type' => 'string'],
                    'note' => ['type' => 'string'],
                    'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ...self::transferToolPropertiesPublic(),
                    ...self::extrasToolProperties(),
                    ...AgentTypeFields::toolProperties(),
                ],
                'required' => ['id'],
            ]),
            'delete_transaction' => self::fn('delete_transaction', 'Propose deleting a transaction by id. Stages Confirm/Cancel.', [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                ],
                'required' => ['id'],
            ]),
            'create_budget' => self::fn('create_budget', 'Propose creating a budget. Stages Confirm/Cancel. type limit (default): a spending limit; length week|month|year required; optional start_date YYYY-MM-DD (today or earlier): the limit starts that day and its periods repeat from it (monthly from the 15th runs 15th → 14th, weekly from that weekday); without start_date it starts at the beginning of the current calendar week/month/year (so spending already made this period counts) — pass today\'s date only if the user wants it to start today. align_to_calendar is a legacy flag (true = start of the current calendar period). type goal: a savings goal; amount is the target, tag_ids are the savings tags whose transactions count as contributions from the start date (transfers into savings logged as expenses add to it, withdrawals subtract), optional start_date (YYYY-MM-DD, default today, may be in the past: contributions count from that day), target_date deadline (today or later) and start_amount already saved; no length. tag_ids required for both; a parent tag includes its child tags (no need to list them too).', [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['limit', 'goal']],
                    'title' => ['type' => 'string'],
                    'amount' => ['type' => 'number', 'description' => 'Limit per period, or the goal target'],
                    'length' => ['type' => 'string', 'enum' => ['week', 'month', 'year'], 'description' => 'Limits only (required)'],
                    'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'align_to_calendar' => ['type' => 'boolean', 'description' => 'Limits only, legacy: true = start at the current calendar week/month/year (the default when start_date is omitted)'],
                    'start_date' => ['type' => 'string', 'description' => 'Optional start YYYY-MM-DD, today or earlier. Limits: periods repeat from this day (default: start of the current calendar week/month/year). Goals: progress counts transactions from this day (default today; not after target_date)'],
                    'target_date' => ['type' => 'string', 'description' => 'Goals only: optional deadline YYYY-MM-DD, today or later'],
                    'goal_type' => ['type' => 'string', 'enum' => ['savings', 'runway', 'streak', 'debt', 'savings_rate'], 'description' => 'Goals only: savings (default, reach a target amount), runway (account balance covers N months of spending), streak (N days in a row spending at most a daily cap), debt (pay a debt down to 0), savings_rate (keep at least X% of monthly income)'],
                    'goal_config' => ['type' => 'object', 'description' => 'Goals only, by goal_type: runway {target_months (default 6), lookback_months (default 3)}; streak {target_days (default 14), daily_limit}; debt {initial_paid}; savings_rate {target_rate percent, default 20}', 'additionalProperties' => true],
                    'start_amount' => ['type' => 'number', 'description' => 'Goals only: optional amount already saved before tracking'],
                ],
                'required' => [],
            ]),
            default => throw new \InvalidArgumentException("No shared definition for tool: {$name}"),
        };
    }

    /**
     * @param array{type: string, properties: array<string, mixed>|\stdClass, required?: list<string>} $parameters
     * @return array<string, mixed>
     */
    public static function fn(string $name, string $description, array $parameters): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => $parameters,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $result
     * @return array{ok: bool, control: null, result: array<string, mixed>}
     */
    public static function ok(array $result): array
    {
        return ['ok' => true, 'control' => null, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $result
     * @return array{ok: bool, control: 'ui_sent', result: array<string, mixed>}
     */
    public static function uiStop(array $result): array
    {
        return ['ok' => true, 'control' => 'ui_sent', 'result' => $result];
    }

    /**
     * @param array<string, mixed> $result
     * @return array{ok: bool, control: 'ask_user', result: array<string, mixed>}
     */
    public static function askStop(array $result): array
    {
        return ['ok' => true, 'control' => 'ask_user', 'result' => $result];
    }

    /**
     * @param array<string, mixed> $result
     * @return array{ok: bool, control: 'confirm_staged', result: array<string, mixed>}
     */
    public static function confirmStop(array $result): array
    {
        return ['ok' => true, 'control' => 'confirm_staged', 'result' => $result];
    }

    /**
     * Text safe to hand back to the model. Our own validation stays; driver and SQL
     * messages stay in the log at the call site.
     */
    public static function safeToolError(\Throwable $e): string
    {
        if ($e instanceof \InvalidArgumentException || $e instanceof ValidationException) {
            return $e->getMessage();
        }

        return 'Tool failed';
    }

    /**
     * @return array{ok: bool, control: null, result: array<string, mixed>}
     */
    public static function fail(string $message): array
    {
        return ['ok' => false, 'control' => null, 'result' => ['error' => $message]];
    }

    // ---------------------------------------------------------------------
    // Read tools
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function getMe(User $user): array
    {
        $prefs = $user->resolvedPreferences();

        return [
            'user_id' => (int) $user->id,
            'email' => $user->email,
            'today' => $user->todayDateString(),
            'timezone' => $user->timezone(),
            'money_format' => $prefs['moneyFormat'] ?? null,
            'date_format' => $prefs['dateFormat'] ?? null,
            'decimals' => $prefs['decimals'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listTags(User $user, AgentSession $session, array $args = []): array
    {
        $withArchived = ($args['include_archived'] ?? false) === true;
        $tags = $this->listTags->execute($user, $withArchived);
        $items = $tags->map(static fn (Tag $tag): array => [
            'id' => (int) $tag->id,
            'title' => (string) $tag->title,
            'emoji' => (string) $tag->emoji,
            'parent_id' => $tag->parent_id !== null ? (int) $tag->parent_id : null,
            'role' => (string) $tag->role,
            ...($tag->isAccount() && $tag->initial_balance !== null ? ['initial_balance' => (float) $tag->initial_balance] : []),
            ...($tag->default_transaction_type_id !== null ? ['default_transaction_type_id' => (int) $tag->default_transaction_type_id] : []),
            ...($tag->trashed() ? ['archived' => true] : []),
        ])->values()->all();

        $session->setDomain('tags');
        $session->setLastList(array_map(
            static fn (array $item): array => [
                'id' => $item['id'],
                'title' => $item['title'],
                'emoji' => $item['emoji'],
            ],
            $items,
        ));

        return ['count' => count($items), 'tags' => $items];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function listRecent(User $user, AgentSession $session, array $args): array
    {
        $limit = $this->clampInt($args['limit'] ?? 10, 1, self::MAX_RECENT);
        $transactions = $this->listTransactions->execute($user)->take($limit)->values();
        $items = $transactions->map(fn (Transaction $tx): array => $this->serializeTransaction($user, $tx))->all();

        $session->setDomain('transactions');
        $session->setLastList(array_map(
            static fn (array $item): array => [
                'id' => $item['id'],
                'title' => $item['note'] !== '' ? $item['note'] : $item['amount_formatted'],
            ],
            $items,
        ));

        return ['count' => count($items), 'transactions' => $items];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function listTransactions(User $user, AgentSession $session, array $args): array
    {
        $limit = $this->clampInt($args['limit'] ?? 30, 1, self::MAX_TRANSACTIONS_PAGE);
        $from = $this->optionalDate($args['from'] ?? null);
        $to = $this->optionalDate($args['to'] ?? null);
        $tagId = isset($args['tag_id']) && is_numeric($args['tag_id']) ? (int) $args['tag_id'] : null;
        $noteContains = is_string($args['note_contains'] ?? null) ? trim((string) $args['note_contains']) : '';

        // A parent tag includes its child tags.
        $tagIds = $tagId !== null ? TagTree::for($user)->expand([$tagId]) : [];

        $transactions = $this->listTransactions->execute($user)->filter(function (Transaction $tx) use ($from, $to, $tagId, $tagIds, $noteContains): bool {
            $at = $tx->at?->format('Y-m-d');

            if ($from !== null && ($at === null || $at < $from)) {
                return false;
            }

            if ($to !== null && ($at === null || $at > $to)) {
                return false;
            }

            if ($tagId !== null && !$tx->tags->contains(fn (Tag $tag): bool => in_array((int) $tag->id, $tagIds, true))) {
                return false;
            }

            if ($noteContains !== '' && !str_contains(mb_strtolower((string) ($tx->note ?? '')), mb_strtolower($noteContains))) {
                return false;
            }

            return true;
        })->take($limit)->values();

        $items = $transactions->map(fn (Transaction $tx): array => $this->serializeTransaction($user, $tx))->all();

        $session->setDomain('transactions');
        $session->setLastList(array_map(
            static fn (array $item): array => [
                'id' => $item['id'],
                'title' => $item['note'] !== '' ? $item['note'] : $item['amount_formatted'],
            ],
            $items,
        ));

        return [
            'count' => count($items),
            'filters' => [
                'from' => $from,
                'to' => $to,
                'tag_id' => $tagId,
                'note_contains' => $noteContains !== '' ? $noteContains : null,
                'limit' => $limit,
            ],
            'transactions' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listBudgets(User $user, AgentSession $session): array
    {
        $budgets = $this->listBudgets->execute($user);
        $now = $user->nowInTimezone();
        $items = [];
        $list = [];

        foreach ($budgets as $budget) {
            $period = $budget->periods->first(fn (BudgetPeriod $period) => $period->ends_at === null);

            if (!$period) {
                continue;
            }

            $label = $budget->label($period);
            $items[] = $budget->isGoal()
                ? $this->planning->goalStatus($user, $budget, $label)
                : $this->planning->budgetPeriodStatus($user, $budget, $period, $now, $label);
            $list[] = ['id' => (int) $budget->id, 'title' => $label];
        }

        $session->setDomain('budgets');
        $session->setLastList($list);

        return ['count' => count($items), 'budgets' => $items];
    }

    /**
     * @return array<string, mixed>
     */
    public function listRecurring(User $user): array
    {
        $rules = $this->listRecurring->execute($user);
        $items = $rules->map(function ($rule) use ($user): array {
            return [
                'id' => (int) $rule->id,
                'amount' => (float) $rule->amount,
                'amount_formatted' => UserFormatter::formatMoney($user, (float) $rule->amount),
                'note' => (string) ($rule->note ?? ''),
                'frequency' => $rule->frequency->value,
                'active' => (bool) $rule->active,
                'next_run_at' => $rule->next_run_at?->format('Y-m-d'),
                'transaction_type_id' => $rule->transaction_type_id !== null ? (int) $rule->transaction_type_id : null,
                'data' => $rule->data ?: (object) [],
                'type' => $rule->transactionType?->label(),
                'service' => trim((string) (($rule->data ?? [])['service'] ?? '')) ?: null,
                'tag_ids' => $rule->tags->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            ];
        })->values()->all();

        return ['count' => count($items), 'recurring' => $items];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function convertCurrency(User $user, array $args): array
    {
        if (!isset($args['amount']) || !is_numeric($args['amount'])) {
            throw new \InvalidArgumentException('amount is required');
        }
        $amount = (float) $args['amount'];
        $currency = (string) ($args['currency'] ?? '');
        $date = $this->optionalDate($args['date'] ?? null) ?? $user->todayDateString();

        if (NbuRates::normalize($currency) === null) {
            return ['ok' => false, 'error' => "Unknown currency: {$currency}. Ask the user which currency it is."];
        }

        $converted = app(NbuRates::class)->toUah($amount, $currency, $date);

        if ($converted === null) {
            return ['ok' => false, 'error' => 'No NBU rate is available for ' . strtoupper($currency) . " on {$date}. Ask the user for the UAH amount or the rate."];
        }

        $original = self::plainNumber(abs($amount)) . ' ' . $converted['currency'];
        $rate = rtrim(rtrim(number_format($converted['rate'], 4, '.', ''), '0'), '.');

        return $converted + [
            'ok' => true,
            'date' => $date,
            'uah_formatted' => UserFormatter::formatMoney($user, $converted['uah']),
            'note_suffix' => '(' . $original . ' @ ' . $rate . ' NBU ' . UserFormatter::formatDate($user, $converted['rate_date']) . ')',
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function periodSummary(User $user, array $args): array
    {
        $month = is_string($args['month'] ?? null) && preg_match('/^\d{4}-\d{2}$/', $args['month'])
            ? $args['month']
            : $user->nowInTimezone()->format('Y-m');

        $transactions = AgentFlow::rows($this->listTransactions->execute($user))
            ->filter(fn (Transaction $tx) => $tx->at && $tx->at->format('Y-m') === $month);

        ['income' => $income, 'expenses' => $expense] = AgentFlow::totals($transactions);

        // Top-level tags, each including its child tags; a transaction counts once per top-level tag,
        // a split only with its part, and a categorised transfer fee as spending of its category.
        $byTag = AgentFlow::byRootTag(TagTree::for($user), $transactions, AgentFlow::accountIds($user));

        $top = collect($byTag)->sortByDesc('amount')->take(5)->values()->map(function (array $row) use ($user): array {
            return [
                'id' => $row['id'],
                'title' => $row['title'],
                'emoji' => $row['emoji'],
                'amount' => $row['amount'],
                'amount_formatted' => UserFormatter::formatMoney($user, -1 * $row['amount']),
            ];
        })->all();

        return [
            'month' => $month,
            'income' => $income,
            'income_formatted' => UserFormatter::formatMoney($user, $income),
            'expenses' => $expense,
            'expenses_formatted' => UserFormatter::formatMoney($user, $expense),
            'net' => $income + $expense,
            'net_formatted' => UserFormatter::formatMoney($user, $income + $expense),
            'transaction_count' => $transactions->count(),
            'top_expense_tags' => $top,
        ];
    }

    // ---------------------------------------------------------------------
    // ask_user
    // ---------------------------------------------------------------------

    /**
     * Validate ask_user arguments and store the agent_ask pending slot.
     *
     * @param array<string, mixed> $args
     * @return array{question: string, suggestions: list<string>}
     */
    public function stageAsk(AgentSession $session, array $args): array
    {
        $question = trim((string) ($args['question'] ?? ''));

        if ($question === '') {
            throw new \InvalidArgumentException('question is required');
        }
        $question = mb_substr($question, 0, 2000);

        $suggestions = [];

        if (is_array($args['suggestions'] ?? null)) {
            foreach ($args['suggestions'] as $suggestion) {
                if (!is_string($suggestion)) {
                    continue;
                }
                $label = mb_substr(trim($suggestion), 0, 64);

                if ($label !== '') {
                    $suggestions[] = $label;
                }

                if (count($suggestions) >= 6) {
                    break;
                }
            }
        }

        $session->setPending([
            'type' => 'agent_ask',
            'question' => $question,
            'suggestions' => $suggestions,
        ]);
        $session->setSummary('Waiting for user answer.');

        return ['question' => $question, 'suggestions' => $suggestions];
    }

    // ---------------------------------------------------------------------
    // Staged mutations: validation + preview text (no writes)
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $args
     * @return list<string> New (not yet existing) tag titles.
     */
    public function prepareCreateTags(User $user, array $args): array
    {
        return $this->filterNewTagTitles($user, $this->parseTitles($args['titles'] ?? []));
    }

    /**
     * @param array<string, mixed> $args
     * @return list<array{id: int, before: string, after: string}>
     */
    public function prepareRenameTags(User $user, AgentSession $session, array $args): array
    {
        $raw = is_array($args['proposals'] ?? null) ? $args['proposals'] : [];

        return $this->resolveRenameProposals($user, $session, $raw);
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    public function prepareCreateTransaction(User $user, array $args): array
    {
        if (($args['kind'] ?? null) === Transaction::KIND_TRANSFER) {
            return $this->prepareTransfer($user, $args);
        }

        $typed = $this->typeFields->fromArgs($user, $args);
        $type = $typed['type'];
        $values = $type ? AgentTypeFields::evaluate($type, $typed['fields']) : [];

        if (isset($args['amount']) && is_numeric($args['amount']) && (float) $args['amount'] != 0.0) {
            $amount = (float) $args['amount'];
        } else {
            $amount = $type ? TransactionTypeData::filledAmount($type, $values, -1) : null;

            if ($amount === null) {
                throw new \InvalidArgumentException(isset($args['amount']) ? 'amount must be non-zero' : 'amount is required');
            }
        }

        $at = $this->optionalDate($args['at'] ?? null) ?? $user->todayDateString();
        $note = is_string($args['note'] ?? null) ? mb_substr(trim((string) $args['note']), 0, 255) : null;
        $tagIds = $this->sanitizeOwnedTagIds($user, [...(is_array($args['tag_ids'] ?? null) ? $args['tag_ids'] : []), ...($type?->defaultTagIds() ?? [])]);

        // Values the type could not take ("mood: great") are kept in the note, not lost.
        $note = AgentTypeFields::noteWithDropped($note, $typed['dropped_values'] ?? []);

        $payload = [
            'amount' => $amount,
            'at' => $at,
            'note' => $note,
            'tag_ids' => $tagIds,
        ];

        if ($type) {
            $payload['transaction_type_id'] = (int) $type->id;
            $payload['fields'] = $typed['fields'];
        }

        $this->applyExtras($user, $args, $payload, null, $tagIds, $amount);

        $card = $this->transactionCard($user, 'create', $payload);
        $out = ['payload' => $payload, 'preview' => self::cardText($card), 'card' => $card];

        if ($typed['dropped'] !== []) {
            $out['dropped_fields'] = $typed['dropped'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    public function prepareUpdateTransaction(User $user, array $args): array
    {
        $id = isset($args['id']) && is_numeric($args['id']) ? (int) $args['id'] : 0;
        $tx = $user->transactions()->with('tags')->find($id);

        if (!$tx) {
            throw new \InvalidArgumentException('transaction not found');
        }

        $kind = $args['kind'] ?? $tx->kind;

        if ($kind === Transaction::KIND_TRANSFER) {
            return $this->prepareTransfer($user, $args, $tx);
        }

        if ($tx->isTransfer() && !(array_key_exists('amount', $args) && is_numeric($args['amount']) && (float) $args['amount'] != 0.0)) {
            throw new \InvalidArgumentException('amount is required (signed: negative=expense, positive=income) to turn a transfer into a transaction');
        }

        $amount = array_key_exists('amount', $args) && is_numeric($args['amount'])
            ? (float) $args['amount']
            : (float) $tx->amount;
        $at = $this->optionalDate($args['at'] ?? null) ?? $tx->at->format('Y-m-d');
        $note = array_key_exists('note', $args)
            ? (is_string($args['note']) ? mb_substr(trim($args['note']), 0, 255) : null)
            : $tx->note;
        $tagIds = array_key_exists('tag_ids', $args)
            ? $this->sanitizeOwnedTagIds($user, $args['tag_ids'])
            : $tx->tags->pluck('id')->map(fn ($id) => (int) $id)->all();

        $payload = [
            'id' => $id,
            'amount' => $amount,
            'at' => $at,
            'note' => $note,
            'tag_ids' => $tagIds,
        ];

        if ($tx->isTransfer()) {
            $payload['kind'] = Transaction::KIND_STANDARD;
        }

        $typed = $this->typeFields->fromArgs($user, $args, $tx);

        if (($typed['dropped_values'] ?? []) !== []) {
            $payload['note'] = AgentTypeFields::noteWithDropped($payload['note'], $typed['dropped_values']);
        }

        if ($typed['touched']) {
            $payload['transaction_type_id'] = $typed['cleared'] ? null : (int) $typed['type']->id;
            $payload['fields'] = $typed['fields'];

            if (!$typed['cleared'] && !array_key_exists('amount', $args)) {
                // Changed inputs refill the amount while it still matched the computed total.
                $refill = TransactionTypeData::forUpdate($user, $tx, ['transaction_type_id' => $payload['transaction_type_id'], 'data' => AgentTypeFields::evaluate($typed['type'], $typed['fields'], is_array($tx->data) ? $tx->data : [])], false);
                $payload['amount'] = $refill['amount'] ?? $amount;
            }
        }

        $this->applyExtras($user, $args, $payload, $tx->isTransfer() ? null : $tx, $tagIds, (float) $payload['amount']);

        $card = $this->transactionCard($user, 'update', $payload, $tx);
        $out = ['payload' => $payload, 'preview' => self::cardText($card), 'card' => $card];

        if ($typed['dropped'] !== []) {
            $out['dropped_fields'] = $typed['dropped'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    public function prepareDeleteTransaction(User $user, array $args): array
    {
        $id = isset($args['id']) && is_numeric($args['id']) ? (int) $args['id'] : 0;
        $tx = $user->transactions()->with('tags')->find($id);

        if (!$tx) {
            throw new \InvalidArgumentException('transaction not found');
        }

        $payload = ['id' => $id];
        $card = $this->transactionCard($user, 'delete', [
            'kind' => $tx->kind,
            'from_tag_id' => $tx->transferTagId(Transaction::LINK_FROM),
            'to_tag_id' => $tx->transferTagId(Transaction::LINK_TO),
            'amount' => (float) $tx->amount,
            'at' => $tx->at->format('Y-m-d'),
            'note' => $tx->note,
            'tag_ids' => $tx->tags->pluck('id')->map(fn ($tagId) => (int) $tagId)->all(),
            'transaction_type_id' => $tx->transaction_type_id,
            'data' => is_array($tx->data) ? $tx->data : [],
            ...self::storedExtras($tx),
        ], $tx);

        return ['payload' => $payload, 'preview' => self::cardText($card), 'card' => $card];
    }

    /**
     * The confirm card for one transaction, in the Telegram card layout (091e6ff): title by kind
     * (Income / Expense; Receipt only when photos are attached), the signed amount as in the List
     * view, 📅 DD.MM.YYYY (user date format), 📝 note, 📎 files, 🏷 tags. Updates carry the old
     * value of each changed field in `before`.
     *
     * @param 'create'|'delete'|'update' $mode
     * @param array{amount?: mixed, at?: mixed, note?: mixed, tag_ids?: mixed} $payload
     * @return array<string, mixed>
     */
    public function transactionCard(User $user, string $mode, array $payload, ?Transaction $before = null, int $files = 0): array
    {
        if (($payload['kind'] ?? null) === Transaction::KIND_TRANSFER) {
            return $this->transferCard($user, $mode, $payload, $before);
        }

        $amount = (float) ($payload['amount'] ?? 0);
        $at = (string) ($payload['at'] ?? $user->todayDateString());
        $note = is_string($payload['note'] ?? null) && $payload['note'] !== '' ? $payload['note'] : null;
        $tagIds = array_map('intval', is_array($payload['tag_ids'] ?? null) ? $payload['tag_ids'] : []);
        $kind = $files > 0 ? 'Receipt' : ($amount > 0 ? 'Income' : 'Expense');

        $card = [
            'type' => 'transaction',
            'mode' => $mode,
            'kind' => strtolower($kind),
            'title' => match ($mode) {
                'update' => 'Edit ' . strtolower($kind),
                'delete' => 'Delete ' . strtolower($kind),
                default => $kind,
            },
            'amount' => $amount,
            'amount_formatted' => self::signedMoney($user, $amount),
            'date' => UserFormatter::formatDate($user, $at),
            'note' => $note,
            'tags' => $this->tagLabelList($user, $tagIds),
            'files' => $files,
        ];

        // ⛽ Fuel · Liters 40 l · …: the type and its values (fields = new values, merged over the old ones).
        $typeId = array_key_exists('transaction_type_id', $payload) ? $payload['transaction_type_id'] : $before?->transaction_type_id;
        $type = $typeId ? $user->transactionTypes()->withTrashed()->find((int) $typeId) : null;

        $this->cardExtras($user, $card, $payload, $before, false);

        if ($type instanceof TransactionType) {
            $previous = is_array($payload['data'] ?? null) ? $payload['data'] : (is_array($before?->data) ? $before->data : []);
            $values = AgentTypeFields::evaluate($type, is_array($payload['fields'] ?? null) ? $payload['fields'] : [], $previous);
            $card['type_line'] = AgentTypeFields::cardLine($type, $values, $user);
        }

        if ($mode === 'update' && $before) {
            $oldTags = $before->tags->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $changed = [];

            if (round((float) $before->amount, 2) !== round($amount, 2)) {
                $changed['amount_formatted'] = self::signedMoney($user, (float) $before->amount);
            }

            if ($before->at->format('Y-m-d') !== $at) {
                $changed['date'] = UserFormatter::formatDate($user, $before->at->format('Y-m-d'));
            }

            if (($before->note ?: null) !== $note) {
                $changed['note'] = $before->note ?: '—';
            }

            if ($oldTags !== collect($tagIds)->sort()->values()->all()) {
                $changed['tags'] = $this->tagLabelList($user, $oldTags);
            }
            $card['before'] = (object) $changed;
        }

        return $card;
    }

    /**
     * Plain-text twin of a transaction card (transcript, shared history, non-card clients).
     *
     * @param array<string, mixed> $card
     */
    public static function cardText(array $card): string
    {
        $before = (array) ($card['before'] ?? []);
        $diff = static fn (string $key, string $value): string => isset($before[$key])
            ? (is_array($before[$key]) ? (implode(' · ', $before[$key]) ?: 'No tags') : (string) $before[$key]) . ' → ' . $value
            : $value;
        $tags = $card['tags'] === [] ? 'No tags' : implode(' · ', $card['tags']);

        if (($card['kind'] ?? null) === Transaction::KIND_TRANSFER) {
            $lines = [$card['title'], $diff('amount_formatted', (string) $card['amount_formatted']), '📅 ' . $diff('date', (string) $card['date'])];

            if ($card['note'] !== null || isset($before['note'])) {
                $lines[] = '📝 ' . $diff('note', (string) ($card['note'] ?? '—'));
            }
            $lines[] = '↔️ ' . (isset($before['route']) ? $before['route'] . ' → ' : '') . $card['route'];

            foreach ($card['extra_lines'] ?? [] as $line) {
                $lines[] = $line;
            }

            return implode("\n", $lines);
        }

        $lines = [$card['title'], $diff('amount_formatted', (string) $card['amount_formatted']), '📅 ' . $diff('date', (string) $card['date'])];

        if ($card['note'] !== null || isset($before['note'])) {
            $lines[] = '📝 ' . $diff('note', (string) ($card['note'] ?? '—'));
        }

        if (($card['files'] ?? 0) > 0) {
            $lines[] = '📎 ' . ($card['files_label'] ?? ($card['files'] . ' photo' . ($card['files'] === 1 ? '' : 's')));
        }

        if (!empty($card['type_line'])) {
            $lines[] = (string) $card['type_line'];
        }
        $lines[] = TelegramSupport::tagLine($diff('tags', $tags));

        foreach ($card['extra_lines'] ?? [] as $line) {
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /** "+1 234,5" for income, "-350" for expenses: the List view convention. */
    public static function signedMoney(User $user, float $amount): string
    {
        $formatted = UserFormatter::formatMoney($user, $amount);

        return $amount > 0 && !str_starts_with($formatted, '+') ? '+' . $formatted : $formatted;
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    public function prepareCreateBudget(User $user, array $args): array
    {
        $type = (string) ($args['type'] ?? 'limit');

        if (!in_array($type, ['limit', 'goal'], true)) {
            throw new \InvalidArgumentException('type must be limit|goal');
        }

        $expanded = ($args['type'] ?? null) === 'goal' && is_string($args['goal_type'] ?? null) && !in_array($args['goal_type'], ['', 'savings', 'debt'], true);

        if ($expanded && (!isset($args['amount']) || !is_numeric($args['amount']))) {
            // Runway / streak / savings rate take their target from goal_config; debt needs the debt amount.
            $args['amount'] = 1;
        }

        if (!isset($args['amount']) || !is_numeric($args['amount'])) {
            throw new \InvalidArgumentException('amount is required');
        }
        $amount = (float) $args['amount'];

        if ($amount <= 0) {
            throw new \InvalidArgumentException('amount must be positive');
        }

        if ($amount > 99_999_999.99) {
            throw new \InvalidArgumentException('amount is too large');
        }

        if ($type === 'goal' && isset($args['goal_type']) && !in_array($args['goal_type'], [null, '', 'savings'], true)) {
            return $this->prepareCreateExpandedGoal($user, $args);
        }

        if ($type === 'goal') {
            return $this->prepareCreateGoal($user, $args, round($amount, 2));
        }

        $length = (string) ($args['length'] ?? '');

        if (!in_array($length, ['week', 'month', 'year'], true)) {
            throw new \InvalidArgumentException('length must be week|month|year');
        }

        $tagIds = $this->sanitizeOwnedTagIds($user, $args['tag_ids'] ?? []);

        if ($tagIds === []) {
            throw new \InvalidArgumentException('tag_ids required (at least one owned tag)');
        }

        $title = is_string($args['title'] ?? null) ? mb_substr(trim((string) $args['title']), 0, 255) : null;
        $startDate = $this->planning->dateArg($args['start_date'] ?? null, 'start_date');

        if ($startDate !== null && $startDate > $user->todayDateString()) {
            throw new \InvalidArgumentException('start_date cannot be in the future');
        }

        // Default (no start_date): calendar weeks/months/years, counting from the start of the
        // current one. Legacy align_to_calendar=false means "start today".
        if ($startDate === null && array_key_exists('align_to_calendar', $args) && !filter_var($args['align_to_calendar'], FILTER_VALIDATE_BOOL)) {
            $startDate = $user->todayDateString();
        }
        $lengthEnum = BudgetLength::from($length);
        $notBefore = $startDate ?? $lengthEnum->calendarStart($user->nowInTimezone())->toDateString();

        $payload = [
            'title' => $title !== '' ? $title : null,
            'amount' => $amount,
            'length' => $length,
            'tag_ids' => $tagIds,
            'start_date' => $startDate,
        ];

        $preview = 'Create limit:' . "\n"
            . ($title ? "{$title}\n" : '')
            . UserFormatter::formatMoney($user, $amount) . " / {$length}\n"
            . 'Tags: ' . $this->tagLabels($user, $tagIds) . "\n"
            . 'Period: ' . $this->planning->limitPeriodHint($user, $lengthEnum, $lengthEnum->anchorFor($startDate), $notBefore);

        return ['payload' => $payload, 'preview' => $preview];
    }

    // ---------------------------------------------------------------------
    // Apply a confirmed mutation (writes)
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $payload
     */
    public function applyCreateTransaction(User $user, array $payload, TransactionSource $source): Transaction
    {
        $tagIds = $this->sanitizeOwnedTagIds($user, $payload['tag_ids'] ?? []);

        if (($payload['kind'] ?? null) === Transaction::KIND_TRANSFER) {
            return $this->createTransaction->execute($user, self::transferData($payload), $source);
        }

        $data = [
            'amount' => (float) $payload['amount'],
            'at' => (string) $payload['at'],
            'note' => $payload['note'] ?? null,
            'tags' => $tagIds,
        ];

        if (!empty($payload['transaction_type_id'])) {
            // Lenient like the card: a required field may still be missing; new select options are kept.
            $data += ['transaction_type_id' => (int) $payload['transaction_type_id'], 'data' => (array) ($payload['fields'] ?? []), 'add_options' => true];
        }

        $this->extrasData($payload, $data);

        $transaction = $this->createTransaction->execute($user, $data, $source, requireAllFields: false);
        $this->logMetricReadings($user, $transaction, $payload);

        return $transaction;
    }

    /**
     * Null when the transaction no longer exists.
     *
     * @param array<string, mixed> $payload
     */
    public function applyUpdateTransaction(User $user, array $payload): ?Transaction
    {
        $id = (int) ($payload['id'] ?? 0);
        $tx = $user->transactions()->find($id);

        if (!$tx) {
            return null;
        }

        if (($payload['kind'] ?? null) === Transaction::KIND_TRANSFER) {
            return $this->updateTransaction->execute($user, $tx, self::transferData($payload));
        }

        // UpdateTransactionAction re-checks ownership and keeps deleted tags the
        // transaction already carries; sanitizeOwnedTagIds() would drop them.
        $data = [
            'amount' => (float) $payload['amount'],
            'at' => (string) $payload['at'],
            'note' => $payload['note'] ?? null,
            'tags' => is_array($payload['tag_ids'] ?? null) ? $payload['tag_ids'] : [],
        ];

        if (($payload['kind'] ?? null) === Transaction::KIND_STANDARD) {
            $data['kind'] = Transaction::KIND_STANDARD;
        }

        if (array_key_exists('transaction_type_id', $payload)) {
            $data += ['transaction_type_id' => $payload['transaction_type_id'], 'data' => (array) ($payload['fields'] ?? []), 'add_options' => true];
        }

        $this->extrasData($payload, $data);

        $saved = $this->updateTransaction->execute($user, $tx, $data, requireAllFields: false);
        $this->logMetricReadings($user, $saved, $payload);

        return $saved;
    }

    /**
     * False when the transaction no longer exists.
     *
     * @param array<string, mixed> $payload
     */
    public function applyDeleteTransaction(User $user, array $payload): bool
    {
        $id = (int) ($payload['id'] ?? 0);
        $tx = $user->transactions()->find($id);

        if (!$tx) {
            return false;
        }

        $this->deleteTransaction->execute($user, $tx);

        return true;
    }

    /**
     * Null when none of the budget's tags are still valid.
     *
     * @param array<string, mixed> $payload
     */
    public function applyCreateBudget(User $user, array $payload): ?Budget
    {
        $tagIds = $this->sanitizeOwnedTagIds($user, $payload['tag_ids'] ?? []);
        $goalType = GoalType::tryFrom((string) ($payload['goal_type'] ?? 'savings')) ?? GoalType::Savings;
        $tagsOptional = ($payload['type'] ?? 'limit') === 'goal' && !$goalType->requiresTags();

        if ($tagIds === [] && !$tagsOptional) {
            return null;
        }

        if (($payload['type'] ?? 'limit') === 'goal') {
            return $this->createBudget->execute($user, [
                'type' => 'goal',
                'goal_type' => $payload['goal_type'] ?? 'savings',
                'goal_config' => is_array($payload['goal_config'] ?? null) ? $payload['goal_config'] : null,
                'title' => $payload['title'] ?? null,
                'amount' => (float) $payload['amount'],
                'tag_ids' => $tagIds,
                'start_date' => $payload['start_date'] ?? null,
                'target_date' => $payload['target_date'] ?? null,
                'start_amount' => isset($payload['start_amount']) ? (float) $payload['start_amount'] : null,
            ]);
        }

        BudgetLength::from((string) $payload['length']);

        return $this->createBudget->execute($user, [
            'title' => $payload['title'] ?? null,
            'amount' => (float) $payload['amount'],
            'length' => (string) $payload['length'],
            'tag_ids' => $tagIds,
            // Null = calendar periods from the start of the current one (CreateBudgetAction).
            'start_date' => $payload['start_date'] ?? null,
        ]);
    }

    /**
     * Create tags (titles should already be filtered with filterNewTagTitles()).
     *
     * @param list<string> $titles
     * @return list<string> "emoji title" labels of the created tags
     */
    public function createTags(User $user, array $titles): array
    {
        $created = [];

        foreach ($titles as $title) {
            $tag = $this->createTag->execute($user, [
                'title' => $title,
                'emoji' => self::DEFAULT_TAG_EMOJI,
                'parent_id' => null,
            ]);
            $created[] = trim($tag->emoji . ' ' . $tag->title);
        }

        return $created;
    }

    /**
     * Normalize a stored rename preview back into proposals.
     *
     * @return list<array{id: int, before: string, after: string}>
     */
    public function normalizeRenameProposals(mixed $rawProposals): array
    {
        $proposals = [];

        foreach (is_array($rawProposals) ? $rawProposals : [] as $proposal) {
            if (!is_array($proposal)) {
                continue;
            }
            $id = is_numeric($proposal['id'] ?? null) ? (int) $proposal['id'] : 0;
            $before = is_string($proposal['before'] ?? null) ? (string) $proposal['before'] : '';
            $after = is_string($proposal['after'] ?? null) ? (string) $proposal['after'] : '';

            if ($id < 1 || $after === '') {
                continue;
            }
            $proposals[] = ['id' => $id, 'before' => $before, 'after' => $after];
        }

        return $proposals;
    }

    /**
     * Apply renames atomically. Throws when a tag changed while the preview was waiting.
     *
     * @param list<array{id: int, before: string, after: string}> $proposals
     */
    public function renameTags(User $user, array $proposals): void
    {
        DB::transaction(function () use ($user, $proposals): void {
            foreach ($proposals as $proposal) {
                $tag = Tag::query()
                    ->where('user_id', $user->id)
                    ->whereKey($proposal['id'])
                    ->first();

                if (!$tag || mb_strtolower(trim($tag->title)) !== mb_strtolower(trim($proposal['before']))) {
                    throw new \RuntimeException('A tag changed while the preview was waiting.');
                }

                $this->updateTag->execute($user, $tag, [
                    'title' => $proposal['after'],
                    'emoji' => $tag->emoji,
                    'parent_id' => $tag->parent_id,
                ]);
            }
        });
    }

    /**
     * Store the current tag list as the session's last_list (after tag writes).
     */
    public function saveTagListSession(User $user, AgentSession $session): void
    {
        $session->setDomain('tags');
        $session->setLastList($this->listTags->execute($user)->map(
            static fn (Tag $tag): array => [
                'id' => (int) $tag->id,
                'title' => (string) $tag->title,
                'emoji' => (string) $tag->emoji,
            ],
        )->values()->all());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function serializeTransaction(User $user, Transaction $tx): array
    {
        return [
            'id' => (int) $tx->id,
            'amount' => (float) $tx->amount,
            'amount_formatted' => UserFormatter::formatMoney($user, (float) $tx->amount),
            'at' => $tx->at?->format('Y-m-d'),
            'note' => (string) ($tx->note ?? ''),
            'source' => $tx->source?->value,
            'kind' => $tx->kind,
            ...($tx->isTransfer() ? [
                'from_tag_id' => $tx->transferTagId(Transaction::LINK_FROM),
                'to_tag_id' => $tx->transferTagId(Transaction::LINK_TO),
                'fee' => TagSplits::fee($tx),
                'received_amount' => TagSplits::received($tx),
                'fee_tag_id' => TagSplits::feeTag($tx)?->id !== null ? (int) TagSplits::feeTag($tx)->id : null,
            ] : []),
            ...(!$tx->isTransfer() && TagSplits::isSplit($tx) ? ['splits' => TagSplits::current($tx)] : []),
            ...(is_array($tx->location) && $tx->location !== [] ? ['location' => $tx->location] : []),
            'tags' => $tx->tags->filter(static fn (Tag $tag): bool => $tag->pivot?->role !== Transaction::LINK_FEE)->map(static fn (Tag $tag): array => [
                'id' => (int) $tag->id,
                'title' => (string) $tag->title,
                'emoji' => (string) $tag->emoji,
            ])->values()->all(),
            ...AgentTypeFields::serialize($tx, $user),
        ];
    }

    /**
     * @param list<string> $titles
     * @return list<string>
     */
    public function filterNewTagTitles(User $user, array $titles): array
    {
        $existing = [];

        foreach ($this->listTags->execute($user) as $tag) {
            $existing[mb_strtolower(trim((string) $tag->title))] = true;
        }

        $out = [];

        foreach ($titles as $title) {
            $key = mb_strtolower(trim($title));

            if ($key === '' || isset($existing[$key])) {
                continue;
            }
            $existing[$key] = true;
            $out[] = mb_substr(trim($title), 0, 255);
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    public function sanitizeOwnedTagIds(User $user, mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $owned = $this->listTags->execute($user)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ownedSet = array_fill_keys($owned, true);
        $ids = [];

        foreach ($raw as $id) {
            if (!is_numeric($id)) {
                continue;
            }
            $id = (int) $id;

            if ($id > 0 && isset($ownedSet[$id])) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<int> $tagIds
     */
    public function tagLabels(User $user, array $tagIds): string
    {
        $tags = $this->listTags->execute($user)->keyBy('id');
        $labels = [];

        foreach ($tagIds as $id) {
            /** @var null|Tag $tag */
            $tag = $tags->get($id);

            if ($tag) {
                $labels[] = trim($tag->emoji . ' ' . $tag->title);
            }
        }

        return implode(', ', $labels);
    }

    public static function plainNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * splits / fee / received / fee category / location / metric readings stored on a transaction, as payload keys.
     *
     * @return array<string, mixed>
     */
    public static function storedExtras(Transaction $tx): array
    {
        $tx->loadMissing('tags');
        $out = [];

        if ($tx->isTransfer()) {
            $extras = TransferData::currentExtras($tx);

            if ($extras['fee'] > 0) {
                $out['fee'] = $extras['fee'];
            }

            if ($extras['received'] !== null) {
                $out['received_amount'] = $extras['received'];
            }

            if ($extras['fee_tag'] !== null) {
                $out['fee_tag_id'] = $extras['fee_tag'];
            }
        } elseif (TagSplits::isSplit($tx)) {
            $out['splits'] = TagSplits::current($tx);
        }

        if (is_array($tx->location) && $tx->location !== []) {
            $out['location'] = $tx->location;
        }

        return $out;
    }

    /**
     * splits / transfer fee / exchange / location / metric readings of create_transaction and update_transaction.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function extrasToolProperties(): array
    {
        return [
            'splits' => ['type' => ['array', 'null'], 'description' => 'Category split of one expense/income across its category tags: [{tag_id, amount}] with positive parts, one for every category tag, together at most |amount|. On an edit, null or [] clears the split; omit to keep it.', 'items' => ['type' => 'object', 'properties' => ['tag_id' => ['type' => 'integer'], 'amount' => ['type' => 'number']], 'required' => ['tag_id', 'amount']]],
            'fee' => ['type' => ['number', 'null'], 'description' => 'Transfer only: fee paid on top of the amount sent (0 or null = no fee). The fee leaves the from account too.'],
            'fee_tag_id' => ['type' => ['integer', 'null'], 'description' => 'Transfer only: category tag of the fee; the fee then counts as spending of that category. Needs a fee.'],
            'received_amount' => ['type' => ['number', 'null'], 'description' => 'Transfer only: amount that arrived on the to account when it differs from the amount sent (exchange between currencies). Null = same as sent.'],
            'location' => ['type' => ['object', 'null'], 'description' => 'Where it happened: {lat, lng, title?, address?}. Null clears it.', 'properties' => ['lat' => ['type' => 'number'], 'lng' => ['type' => 'number'], 'title' => ['type' => 'string'], 'address' => ['type' => 'string']]],
            'metric_readings' => ['type' => 'array', 'description' => 'Metric tracker readings logged on the transaction date once confirmed: [{tracker_id, value, note?}].', 'items' => ['type' => 'object', 'properties' => ['tracker_id' => ['type' => 'integer'], 'value' => ['type' => 'number'], 'note' => ['type' => 'string']], 'required' => ['tracker_id', 'value']]],
        ];
    }

    /**
     * kind / from_tag_id / to_tag_id: the transfer arguments of create_transaction and update_transaction.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function transferToolPropertiesPublic(): array
    {
        return [
            'kind' => ['type' => 'string', 'enum' => [Transaction::KIND_STANDARD, Transaction::KIND_TRANSFER], 'description' => 'transfer = money moved between two account tags'],
            'from_tag_id' => ['type' => 'integer', 'description' => 'transfer: the account tag the money leaves'],
            'to_tag_id' => ['type' => 'integer', 'description' => 'transfer: the account tag the money goes to'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function logMetricReadings(User $user, ?Transaction $tx, array $payload): void
    {
        if (!$tx || !is_array($payload['metric_readings'] ?? null) || $tx->isTransfer()) {
            return;
        }
        $trackers = app(MetricTrackers::class);

        foreach ($payload['metric_readings'] as $reading) {
            $tracker = $user->metricTrackers()->find((int) ($reading['tracker_id'] ?? 0));

            if ($tracker) {
                $trackers->addReading($tracker, [
                    'value' => $reading['value'],
                    'recorded_at' => $tx->at->format('Y-m-d'),
                    'note' => $reading['note'] ?? null,
                ]);
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function goalConfigText(User $user, GoalType $type, array $config, ?float $amount = null): string
    {
        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);

        return match ($type) {
            GoalType::Runway => 'Target: ' . self::plainNumber((float) ($config['target_months'] ?? 6)) . ' months of expenses covered (average of the last ' . (int) ($config['lookback_months'] ?? 3) . ' months)',
            GoalType::Streak => 'Target: ' . (int) ($config['target_days'] ?? 14) . ' days in a row, spending at most ' . $money((float) ($config['daily_limit'] ?? 0)) . ' a day',
            GoalType::Debt => 'Debt: ' . $money((float) $amount) . ((float) ($config['initial_paid'] ?? 0) > 0 ? ', already paid ' . $money((float) $config['initial_paid']) : ''),
            GoalType::SavingsRate => 'Target: keep at least ' . self::plainNumber((float) ($config['target_rate'] ?? 20)) . '% of monthly income',
            GoalType::Savings => 'Target: ' . $money((float) $amount),
        };
    }

    /**
     * Adds splits, transfer fee / exchange, location and metric readings to a transaction card
     * (structured keys for the web card, `extra_lines` for the plain-text twin).
     *
     * @param array<string, mixed> $card
     * @param array<string, mixed> $payload
     */
    private function cardExtras(User $user, array &$card, array $payload, ?Transaction $before, bool $transfer): void
    {
        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);
        $label = fn (?int $id): string => $id ? $this->tagLabels($user, [$id]) : '';
        $lines = [];

        if ($transfer) {
            if (isset($payload['fee']) && (float) $payload['fee'] > 0) {
                $card['fee'] = (float) $payload['fee'];
                $card['fee_formatted'] = $money((float) $payload['fee']);
                $feeTag = isset($payload['fee_tag_id']) ? $label((int) $payload['fee_tag_id']) : null;
                $card['fee_tag'] = $feeTag;
                $lines[] = '💸 Fee ' . $card['fee_formatted'] . ($feeTag ? ' · ' . $feeTag : '');
            }

            if (isset($payload['received_amount'])) {
                $card['received_amount'] = (float) $payload['received_amount'];
                $card['received_formatted'] = $money((float) $payload['received_amount']);
                $lines[] = '📥 Received ' . $card['received_formatted'];
            }
        } elseif (is_array($payload['splits'] ?? null) && $payload['splits'] !== []) {
            $card['splits'] = array_map(fn (array $s): array => [
                'tag_id' => (int) $s['tag_id'],
                'label' => $label((int) $s['tag_id']),
                'amount' => (float) $s['amount'],
                'amount_formatted' => $money((float) $s['amount']),
            ], $payload['splits']);
            $lines[] = '✂️ Split: ' . implode(' · ', array_map(static fn (array $s): string => $s['label'] . ' ' . $s['amount_formatted'], $card['splits']));
        }

        if (is_array($payload['location'] ?? null) && isset($payload['location']['lat'], $payload['location']['lng'])) {
            $loc = $payload['location'];
            $name = trim((string) ($loc['title'] ?? '')) ?: trim((string) ($loc['address'] ?? ''));
            $card['location'] = $loc;
            $card['location_label'] = $name !== '' ? $name : round((float) $loc['lat'], 5) . ', ' . round((float) $loc['lng'], 5);
            $card['location_url'] = TransactionLocation::mapUrl($loc);
            $lines[] = '📍 ' . $card['location_label'];
        } elseif (array_key_exists('location', $payload) && $payload['location'] === null && is_array($before?->location) && $before->location !== []) {
            $card['location_label'] = 'removed';
            $lines[] = '📍 Location removed';
        }

        if (is_array($payload['metric_readings'] ?? null) && $payload['metric_readings'] !== []) {
            $titles = $user->metricTrackers()->whereIn('id', array_column($payload['metric_readings'], 'tracker_id'))->pluck('title', 'id');
            $card['metric_readings'] = array_map(static fn (array $r): array => [
                'tracker_id' => (int) $r['tracker_id'],
                'title' => (string) ($titles[(int) $r['tracker_id']] ?? ''),
                'value' => (float) $r['value'],
            ], $payload['metric_readings']);
            $lines[] = '📏 ' . implode(' · ', array_map(static fn (array $r): string => trim($r['title'] . ' ' . self::plainNumber($r['value'])), $card['metric_readings']));
        }

        if ($lines !== []) {
            $card['extra_lines'] = $lines;
        }
    }

    /**
     * Stage a new transfer, or an edit of one (or turning a transaction into one) when $tx is given.
     *
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string, card: array<string, mixed>}
     */
    private function prepareTransfer(User $user, array $args, ?Transaction $tx = null): array
    {
        $wasTransfer = $tx?->isTransfer() ?? false;
        $input = [
            'from_tag_id' => $args['from_tag_id'] ?? null,
            'to_tag_id' => $args['to_tag_id'] ?? null,
            'tags' => $args['tag_ids'] ?? [],
        ];

        if (isset($args['amount']) && is_numeric($args['amount'])) {
            $input['amount'] = abs((float) $args['amount']);
        }

        $current = match (true) {
            $tx === null => [],
            $wasTransfer => [
                'from' => $tx->transferTagId(Transaction::LINK_FROM),
                'to' => $tx->transferTagId(Transaction::LINK_TO),
                'amount' => (float) $tx->amount,
            ],
            default => ['amount' => abs((float) $tx->amount)],
        };

        try {
            $transfer = TransferData::resolve($user, $input, $current);
        } catch (ValidationException $e) {
            throw new \InvalidArgumentException(collect($e->errors())->flatten()->first() ?? 'invalid transfer');
        }

        $payload = [
            'kind' => Transaction::KIND_TRANSFER,
            'amount' => $transfer['amount'],
            'at' => $this->optionalDate($args['at'] ?? null) ?? ($tx?->at->format('Y-m-d') ?? $user->todayDateString()),
            'note' => array_key_exists('note', $args)
                ? (is_string($args['note']) ? mb_substr(trim($args['note']), 0, 255) : null)
                : $tx?->note,
            'from_tag_id' => $transfer['from'],
            'to_tag_id' => $transfer['to'],
        ];

        if ($tx) {
            $payload = ['id' => (int) $tx->id, ...$payload];
        }

        $currentExtras = $wasTransfer && $tx ? TransferData::currentExtras($tx->loadMissing('tags')) : [];
        $extraInput = [];

        foreach (['fee', 'received_amount', 'fee_tag_id'] as $key) {
            if (array_key_exists($key, $args)) {
                $extraInput[$key] = $args[$key];
            }
        }

        try {
            $extras = TransferData::extras($user, $extraInput, (float) $transfer['amount'], $currentExtras);
        } catch (ValidationException $e) {
            throw new \InvalidArgumentException(collect($e->errors())->flatten()->first() ?? 'invalid transfer');
        }

        if ($extras['fee'] > 0) {
            $payload['fee'] = $extras['fee'];
        }

        if ($extras['received'] !== null) {
            $payload['received_amount'] = $extras['received'];
        }

        if ($extras['fee_tag'] !== null) {
            $payload['fee_tag_id'] = (int) $extras['fee_tag'];
        }

        $this->locationArg($args, $payload, $tx);

        $card = $this->transactionCard($user, $tx ? 'update' : 'create', $payload, $tx);

        return ['payload' => $payload, 'preview' => self::cardText($card), 'card' => $card];
    }

    /**
     * The confirm card of a transfer: neutral amount, 📅, 📝, ↔️ From → To.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function transferCard(User $user, string $mode, array $payload, ?Transaction $before): array
    {
        $amount = (float) ($payload['amount'] ?? 0);
        $at = (string) ($payload['at'] ?? $user->todayDateString());
        $note = is_string($payload['note'] ?? null) && $payload['note'] !== '' ? $payload['note'] : null;
        $route = $this->transferRoute($user, $payload['from_tag_id'] ?? null, $payload['to_tag_id'] ?? null);

        $card = [
            'type' => 'transaction',
            'mode' => $mode,
            'kind' => Transaction::KIND_TRANSFER,
            'title' => match ($mode) {
                'update' => 'Edit transfer',
                'delete' => 'Delete transfer',
                default => 'Transfer',
            },
            'amount' => $amount,
            'amount_formatted' => UserFormatter::formatMoney($user, $amount),
            'date' => UserFormatter::formatDate($user, $at),
            'note' => $note,
            'route' => $route,
            'tags' => [],
            'files' => 0,
        ];
        $this->cardExtras($user, $card, $payload, $before, true);

        if ($mode === 'update' && $before) {
            $changed = [];
            $oldAmount = (float) $before->amount;

            if (!$before->isTransfer() || round($oldAmount, 2) !== round($amount, 2)) {
                $changed['amount_formatted'] = $before->isTransfer()
                    ? UserFormatter::formatMoney($user, $oldAmount)
                    : self::signedMoney($user, $oldAmount);
            }

            if ($before->at->format('Y-m-d') !== $at) {
                $changed['date'] = UserFormatter::formatDate($user, $before->at->format('Y-m-d'));
            }

            if (($before->note ?: null) !== $note) {
                $changed['note'] = $before->note ?: '—';
            }

            if ($before->isTransfer()) {
                $oldRoute = $this->transferRoute($user, $before->transferTagId(Transaction::LINK_FROM), $before->transferTagId(Transaction::LINK_TO));

                if ($oldRoute !== $route) {
                    $changed['route'] = $oldRoute;
                }
            }
            $card['before'] = (object) $changed;
        }

        return $card;
    }

    /** "💳 Mono Black → 💵 Cash" (archived accounts included). */
    private function transferRoute(User $user, mixed $fromId, mixed $toId): string
    {
        $tags = $user->tags()->withTrashed()->whereIn('id', array_filter([(int) $fromId, (int) $toId]))->get()->keyBy('id');
        $label = static fn (mixed $id): string => ($tag = $tags->get((int) $id)) ? trim($tag->emoji . ' ' . $tag->title) : '?';

        return $label($fromId) . ' → ' . $label($toId);
    }

    /**
     * CreateTransactionAction / UpdateTransactionAction input of a confirmed transfer payload.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function transferData(array $payload): array
    {
        return [
            'kind' => Transaction::KIND_TRANSFER,
            'amount' => (float) $payload['amount'],
            'at' => (string) $payload['at'],
            'note' => $payload['note'] ?? null,
            'from_tag_id' => (int) $payload['from_tag_id'],
            'to_tag_id' => (int) $payload['to_tag_id'],
            'fee' => isset($payload['fee']) ? (float) $payload['fee'] : 0.0,
            'received_amount' => isset($payload['received_amount']) ? (float) $payload['received_amount'] : null,
            'fee_tag_id' => isset($payload['fee_tag_id']) ? (int) $payload['fee_tag_id'] : null,
        ] + (array_key_exists('location', $payload) ? ['location' => $payload['location']] : []);
    }

    /**
     * splits, location and metric_readings of a standard transaction proposal. On an edit, a key left out
     * keeps the current value; splits: [] or null clears the split, location: null clears the place.
     * Split parts are validated by TagSplits::links(); tags named only in the split join the transaction.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $payload
     * @param list<int> $tagIds
     */
    private function applyExtras(User $user, array $args, array &$payload, ?Transaction $tx, array $tagIds, float $amount): void
    {
        if (array_key_exists('splits', $args)) {
            $splits = $args['splits'];

            if (is_array($splits) && $splits !== []) {
                $splitIds = [];

                foreach ($splits as $split) {
                    if (is_array($split) && is_numeric($split['tag_id'] ?? null)) {
                        $splitIds[] = (int) $split['tag_id'];
                    }
                }
                $tagIds = array_values(array_unique([...$tagIds, ...$this->sanitizeOwnedTagIds($user, $splitIds)]));
                $payload['tag_ids'] = $tagIds;

                try {
                    TagSplits::links($user, $tagIds, array_values($splits), $amount);
                } catch (ValidationException $e) {
                    throw new \InvalidArgumentException(collect($e->errors())->flatten()->first() ?? 'invalid split');
                }
                $payload['splits'] = array_values(array_map(static fn (array $s): array => ['tag_id' => (int) $s['tag_id'], 'amount' => round((float) $s['amount'], 2)], array_filter($splits, 'is_array')));
            } else {
                $payload['splits'] = null;
            }
        } elseif ($tx && !$tx->isTransfer()) {
            // Keep the current split while the tags and amount still fit it (UpdateTransactionAction does the same).
            $current = TagSplits::current($tx->loadMissing('tags'));

            if ($current !== null) {
                $fits = round(array_sum(array_column($current, 'amount')), 2) <= round(abs($amount), 2)
                    && array_diff(array_column($current, 'tag_id'), $tagIds) === [];

                try {
                    TagSplits::links($user, $tagIds, $fits ? $current : null, $amount);
                    $payload['splits'] = $fits ? $current : null;
                } catch (ValidationException) {
                    $payload['splits'] = null;
                }
            }
        }

        foreach (['fee', 'received_amount'] as $key) {
            if (isset($args[$key]) && $args[$key] !== '' && $args[$key] !== null) {
                throw new \InvalidArgumentException($key . ' is only for transfers (kind "transfer")');
            }
        }

        $this->locationArg($args, $payload, $tx);
        $this->metricReadingsArg($user, $args, $payload);
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $payload
     */
    private function locationArg(array $args, array &$payload, ?Transaction $tx): void
    {
        if (!array_key_exists('location', $args)) {
            if (is_array($tx?->location) && $tx->location !== []) {
                $payload['location'] = $tx->location;
            }

            return;
        }

        $location = $args['location'];

        if ($location === null || $location === '' || $location === []) {
            $payload['location'] = null;

            return;
        }

        if (!is_array($location) || !is_numeric($location['lat'] ?? null) || !is_numeric($location['lng'] ?? null)) {
            throw new \InvalidArgumentException('location must be {lat, lng, title?, address?} or null to clear it');
        }

        $lat = (float) $location['lat'];
        $lng = (float) $location['lng'];

        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw new \InvalidArgumentException('location lat must be -90..90 and lng -180..180');
        }

        $place = ['lat' => round($lat, 6), 'lng' => round($lng, 6)];

        foreach (['title' => 120, 'address' => 255] as $key => $max) {
            $value = trim((string) ($location[$key] ?? ''));

            if ($value !== '') {
                $place[$key] = mb_substr($value, 0, $max);
            }
        }
        $payload['location'] = $place;
    }

    /**
     * metric_readings [{tracker_id, value, note?}] logged on the transaction date once it is confirmed.
     *
     * @param array<string, mixed> $args
     * @param array<string, mixed> $payload
     */
    private function metricReadingsArg(User $user, array $args, array &$payload): void
    {
        if (!is_array($args['metric_readings'] ?? null) || $args['metric_readings'] === []) {
            return;
        }

        $out = [];

        foreach ($args['metric_readings'] as $reading) {
            $id = is_array($reading) && is_numeric($reading['tracker_id'] ?? null) ? (int) $reading['tracker_id'] : 0;

            if ($id < 1 || !$user->metricTrackers()->whereKey($id)->exists()) {
                throw new \InvalidArgumentException('metric_readings: unknown tracker_id; call list_metric_trackers first');
            }

            if (!is_numeric($reading['value'] ?? null)) {
                throw new \InvalidArgumentException('metric_readings: each reading needs a numeric value');
            }
            $note = is_string($reading['note'] ?? null) ? mb_substr(trim($reading['note']), 0, 255) : null;
            $out[] = ['tracker_id' => $id, 'value' => round((float) $reading['value'], 4), 'note' => $note !== '' ? $note : null];
        }
        $payload['metric_readings'] = $out;
    }

    /**
     * splits / location from a stored payload into Create/Update action input.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $data
     */
    private function extrasData(array $payload, array &$data): void
    {
        if (array_key_exists('splits', $payload)) {
            $data['splits'] = $payload['splits'];
        }

        if (array_key_exists('location', $payload)) {
            $data['location'] = $payload['location'];
        }
    }

    /**
     * @param list<int> $tagIds
     * @return list<string>
     */
    private function tagLabelList(User $user, array $tagIds): array
    {
        if ($tagIds === []) {
            return [];
        }

        return $user->tags()->whereIn('id', $tagIds)->orderBy('title')->get(['emoji', 'title'])
            ->map(fn (Tag $tag): string => trim($tag->emoji . ' ' . $tag->title))->values()->all();
    }

    /**
     * @return list<string>
     */
    private function parseTitles(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $titles = [];

        foreach ($raw as $title) {
            if (!is_string($title)) {
                continue;
            }
            $title = mb_substr(trim($title), 0, 255);

            if ($title === '') {
                continue;
            }
            $titles[] = $title;
        }

        return array_values(array_unique(array_slice($titles, 0, 10)));
    }

    /**
     * @param list<array<string, mixed>> $rawProposals
     * @return list<array{id: int, before: string, after: string}>
     */
    private function resolveRenameProposals(User $user, AgentSession $session, array $rawProposals): array
    {
        $lastList = $session->get()['last_list'];
        $byId = [];

        foreach ($lastList as $item) {
            $byId[(int) $item['id']] = true;
        }

        // If last_list empty, allow ids that exist on the account.
        $tags = $this->listTags->execute($user)->keyBy('id');
        $out = [];
        $usedAfter = [];

        foreach ($rawProposals as $proposal) {
            if (!is_array($proposal)) {
                continue;
            }
            $id = is_numeric($proposal['id'] ?? null) ? (int) $proposal['id'] : null;

            if ($id === null) {
                continue;
            }

            if ($byId !== [] && !isset($byId[$id]) && !$tags->has($id)) {
                continue;
            }

            /** @var null|Tag $tag */
            $tag = $tags->get($id);

            if (!$tag) {
                continue;
            }

            $before = trim((string) ($proposal['before'] ?? ''));

            if ($before !== '' && mb_strtolower($before) !== mb_strtolower($tag->title)) {
                continue;
            }

            $after = mb_substr(trim((string) ($proposal['after'] ?? '')), 0, 255);

            if ($after === '' || mb_strtolower($after) === mb_strtolower($tag->title)) {
                continue;
            }

            $afterKey = mb_strtolower($after);
            $duplicate = $tags->contains(function (Tag $other) use ($afterKey, $id): bool {
                return (int) $other->id !== $id && mb_strtolower(trim($other->title)) === $afterKey;
            });

            if ($duplicate || isset($usedAfter[$afterKey])) {
                continue;
            }

            $usedAfter[$afterKey] = true;
            $out[] = [
                'id' => $id,
                'before' => $tag->title,
                'after' => $after,
            ];
        }

        return array_slice($out, 0, 50);
    }

    private function optionalDate(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        // Free text ("tomorrow") still means "no date", so the caller keeps its fallback.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        if (!PeriodRange::isStorableDate($value)) {
            throw new \InvalidArgumentException('date must be a real calendar date (YYYY-MM-DD)');
        }

        return $value;
    }

    private function clampInt(mixed $value, int $min, int $max): int
    {
        $n = is_numeric($value) ? (int) $value : $min;

        return max($min, min($max, $n));
    }

    /**
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareCreateGoal(User $user, array $args, float $amount): array
    {
        $tagIds = $this->sanitizeOwnedTagIds($user, $args['tag_ids'] ?? []);

        if ($tagIds === []) {
            throw new \InvalidArgumentException('tag_ids required (at least one owned tag: the savings tag(s) whose transactions count toward the goal)');
        }

        $title = is_string($args['title'] ?? null) ? mb_substr(trim((string) $args['title']), 0, 255) : null;
        $targetDate = $this->planning->dateArg($args['target_date'] ?? null, 'target_date');

        if ($targetDate !== null && $targetDate < $user->todayDateString()) {
            throw new \InvalidArgumentException(Budget::DEADLINE_ERROR);
        }

        $startDate = $this->planning->dateArg($args['start_date'] ?? null, 'start_date');

        if ($startDate !== null && $startDate > $user->todayDateString()) {
            throw new \InvalidArgumentException('start_date cannot be in the future');
        }

        if ($startDate !== null && $targetDate !== null && $startDate > $targetDate) {
            throw new \InvalidArgumentException('start_date must be on or before target_date');
        }

        $startAmount = null;

        if (isset($args['start_amount']) && $args['start_amount'] !== '') {
            if (!is_numeric($args['start_amount']) || (float) $args['start_amount'] < 0 || (float) $args['start_amount'] > 99_999_999.99) {
                throw new \InvalidArgumentException('start_amount must be zero or more');
            }
            $startAmount = round((float) $args['start_amount'], 2);
        }

        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);
        $preview = 'Create savings goal:' . "\n"
            . ($title ? "{$title}\n" : '')
            . 'Target: ' . $money($amount) . ($targetDate ? ' by ' . UserFormatter::formatDate($user, $targetDate) : '') . "\n"
            . ($startAmount ? 'Already saved: ' . $money($startAmount) . "\n" : '')
            . 'Tags: ' . $this->tagLabels($user, $tagIds) . "\n"
            . 'Counts transactions with these tags from ' . ($startDate && $startDate !== $user->todayDateString() ? UserFormatter::formatDate($user, $startDate) : 'today') . ': transfers into savings (expenses) add, withdrawals subtract.';

        return [
            'payload' => [
                'type' => 'goal',
                'title' => $title !== '' ? $title : null,
                'amount' => $amount,
                'tag_ids' => $tagIds,
                'start_date' => $startDate,
                'target_date' => $targetDate,
                'start_amount' => $startAmount,
            ],
            'preview' => $preview,
        ];
    }

    /**
     * Expanded goal kinds (runway, streak, debt, savings_rate): settings in goal_config, tags optional for
     * runway / debt / savings_rate (see CreateBudgetAction).
     *
     * @param array<string, mixed> $args
     * @return array{payload: array<string, mixed>, preview: string}
     */
    private function prepareCreateExpandedGoal(User $user, array $args): array
    {
        $goalType = GoalType::tryFrom((string) $args['goal_type']);

        if ($goalType === null || $goalType === GoalType::Savings) {
            throw new \InvalidArgumentException('goal_type must be savings|runway|streak|debt|savings_rate');
        }

        $config = $goalType->normalizeConfig(is_array($args['goal_config'] ?? null) ? $args['goal_config'] : []);
        $tagIds = $this->sanitizeOwnedTagIds($user, $args['tag_ids'] ?? []);

        if ($tagIds === [] && $goalType->requiresTags()) {
            throw new \InvalidArgumentException('tag_ids required (at least one owned tag to watch)');
        }

        $amount = null;

        if ($goalType === GoalType::Debt) {
            if (!array_key_exists('amount', $args) || !is_numeric($args['amount']) || (float) $args['amount'] <= 0) {
                throw new \InvalidArgumentException('amount is required: the debt to pay off');
            }
            $amount = round((float) $args['amount'], 2);
        }

        $title = is_string($args['title'] ?? null) ? mb_substr(trim((string) $args['title']), 0, 255) : null;
        $startDate = $this->planning->dateArg($args['start_date'] ?? null, 'start_date');

        if ($startDate !== null && $startDate > $user->todayDateString()) {
            throw new \InvalidArgumentException('start_date cannot be in the future');
        }
        $targetDate = $goalType === GoalType::Debt ? $this->planning->dateArg($args['target_date'] ?? null, 'target_date') : null;

        if ($targetDate !== null && $targetDate < $user->todayDateString()) {
            throw new \InvalidArgumentException(Budget::DEADLINE_ERROR);
        }

        $preview = 'Create ' . strtolower($goalType->label()) . ' goal:' . "\n"
            . ($title ? "{$title}\n" : '')
            . self::goalConfigText($user, $goalType, $config ?? [], $amount) . "\n"
            . ($tagIds !== [] ? 'Tags: ' . $this->tagLabels($user, $tagIds) . "\n" : ($goalType === GoalType::Runway ? "Accounts: all account tags\n" : ''))
            . 'Start: ' . ($startDate ? UserFormatter::formatDate($user, $startDate) : 'today');

        return [
            'payload' => [
                'type' => 'goal',
                'goal_type' => $goalType->value,
                'goal_config' => $config,
                'title' => $title !== '' ? $title : null,
                'amount' => $amount ?? 0,
                'tag_ids' => $tagIds,
                'start_date' => $startDate,
                'target_date' => $targetDate,
            ],
            'preview' => $preview,
        ];
    }
}
