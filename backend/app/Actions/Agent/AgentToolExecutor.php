<?php

namespace App\Actions\Agent;

use App\Actions\Budgets\CreateBudgetAction;
use App\Actions\Budgets\ListBudgetsAction;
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
use App\Enums\TransactionSource;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use App\Support\Currency\NbuRates;
use App\Support\PeriodRange;
use App\Support\TagTree;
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
            'create_transaction' => self::fn('create_transaction', 'Propose creating a transaction. Stages Confirm/Cancel. Amount signed: negative=expense, positive=income (may be omitted when the type fills it from fields). Date YYYY-MM-DD. Money moved between two of the user\'s own accounts (card → cash, card → savings) is a transfer: kind "transfer", a positive amount, from_tag_id and to_tag_id (account tags, role "account" in list_tags), no tag_ids or type; it is not income or an expense.', [
                'type' => 'object',
                'properties' => [
                    'amount' => ['type' => 'number'],
                    'at' => ['type' => 'string', 'description' => 'YYYY-MM-DD; default today'],
                    'note' => ['type' => 'string'],
                    'tag_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ...self::transferToolProperties(),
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
                    ...self::transferToolProperties(),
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
                    'start_amount' => ['type' => 'number', 'description' => 'Goals only: optional amount already saved before tracking'],
                ],
                'required' => ['amount', 'tag_ids'],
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

        $transactions = $this->listTransactions->execute($user)
            ->filter(fn (Transaction $tx) => !$tx->isTransfer() && $tx->at && $tx->at->format('Y-m') === $month);

        $income = (float) $transactions->filter(fn (Transaction $tx) => $tx->amount > 0)->sum('amount');
        $expense = (float) $transactions->filter(fn (Transaction $tx) => $tx->amount < 0)->sum('amount');

        // Top-level tags, each including its child tags; a transaction counts once per top-level tag.
        $tagTree = TagTree::for($user);
        $byTag = [];

        foreach ($transactions->filter(fn (Transaction $tx) => $tx->amount < 0) as $tx) {
            foreach ($tagTree->rootsOf($tx->tags->pluck('id')) as $id) {
                $meta = $tagTree->meta($id);
                $byTag[$id] ??= [
                    'id' => $id,
                    'title' => $meta['title'],
                    'emoji' => $meta['emoji'],
                    'amount' => 0.0,
                ];
                $byTag[$id]['amount'] += abs((float) $tx->amount);
            }
        }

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

        $type = (string) ($args['type'] ?? 'limit');

        if (!in_array($type, ['limit', 'goal'], true)) {
            throw new \InvalidArgumentException('type must be limit|goal');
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

        return $this->createTransaction->execute($user, $data, $source, requireAllFields: false);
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

        return $this->updateTransaction->execute($user, $tx, $data, requireAllFields: false);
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

        if ($tagIds === []) {
            return null;
        }

        if (($payload['type'] ?? 'limit') === 'goal') {
            return $this->createBudget->execute($user, [
                'type' => 'goal',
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
            ] : []),
            'tags' => $tx->tags->map(static fn (Tag $tag): array => [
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

    private static function plainNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * kind / from_tag_id / to_tag_id: the transfer arguments of create_transaction and update_transaction.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function transferToolProperties(): array
    {
        return [
            'kind' => ['type' => 'string', 'enum' => [Transaction::KIND_STANDARD, Transaction::KIND_TRANSFER], 'description' => 'transfer = money moved between two account tags'],
            'from_tag_id' => ['type' => 'integer', 'description' => 'transfer: the account tag the money leaves'],
            'to_tag_id' => ['type' => 'integer', 'description' => 'transfer: the account tag the money goes to'],
        ];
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
        ];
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
}
