<?php

namespace App\Actions\Budgets;

use App\Enums\GoalType;
use App\Models\Budget;
use App\Models\BudgetPeriod;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use App\Support\TagSplits;
use App\Support\TagTree;
use App\Support\TransferData;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Progress of the expanded goal kinds (budgets.goal_type other than 'savings'); classic savings goals
 * stay in CalculateGoalProgressAction, which delegates here. Mirrored in frontend/src/services/goalKinds.js.
 *
 * Every result carries the classic keys (target, saved, remaining, percent, completed, status, ...) so
 * existing consumers (Telegram, digest, report, agents) keep working, plus goal_type and its own keys.
 * Transfers (kind = 'transfer') are never income or expenses; a split row counts only its tag's part.
 *
 * - runway: monthly_burn = expenses over the last lookback_months (rolling, from the first transaction
 *   when the history is shorter, at least one month) per month; current_amount = all-time balance of the
 *   linked account tags (all account tags when none): initial balance + their transactions + transfers in
 *   − transfers out, as in Analytics "Balances Per Tag"; target_amount = target_months × burn.
 * - streak: each day from the start through today passes when spending on the watched tags is at most
 *   daily_limit; current_streak ends today (today counts while it passes), best_streak is the longest run.
 * - debt: paid = initial_paid + payments since the start: expenses on linked category tags and
 *   transfers into linked account tags (transfers out of them, borrowing, count back). Standard rows on an
 *   account tag are not payments, so a payment row tagged with both is counted once.
 * - savings_rate: (income − expenses) / income of the current month; history of the last 6 months.
 */
class CalculateExpandedGoalProgressAction
{
    public const DAYS_PER_MONTH = 30.4375;

    public const PACE_WINDOW_DAYS = 90;

    public const MIN_PACE_DAYS = 30;

    public const WEEKLY_BELOW_DAYS = 61;

    public const HISTORY_MONTHS = 6;

    /**
     * @return array<string, mixed>
     */
    public function execute(Budget $budget, User $user, ?Carbon $asOf = null): array
    {
        $budget->loadMissing('periods.tags');
        $periods = $budget->periods;

        /** @var null|BudgetPeriod $current */
        $current = $periods->first(fn (BudgetPeriod $p) => $p->ends_at === null);
        $latest = $current ?? $periods->sortByDesc(fn (BudgetPeriod $p) => $p->starts_at?->toDateString())->first();
        $first = $periods->sortBy(fn (BudgetPeriod $p) => $p->starts_at?->toDateString())->first();

        $today = CarbonImmutable::parse(($asOf ?? $user->nowInTimezone())->toDateString());
        $startedAt = $first?->starts_at ? CarbonImmutable::parse($first->starts_at->toDateString()) : $today;
        $tagIds = $latest ? $latest->tags->pluck('id')->map(fn ($id) => (int) $id)->values()->all() : [];
        $amount = $latest ? (float) $latest->amount : 0.0;
        $type = $budget->goalType();
        $config = $budget->goalConfig();

        $base = [
            'goal_type' => $type->value,
            'start_amount' => 0.0,
            'contributed' => 0.0,
            'started_at' => $startedAt->toDateString(),
            'target_date' => null,
            'days_left' => null,
            'overdue' => false,
            'required_amount' => null,
            'required_per' => null,
            'monthly_pace' => 0.0,
            'projected_date' => null,
            'tag_ids' => $tagIds,
            'monobank_jar' => false,
            'monobank_jar_linked' => false,
        ];

        $result = match ($type) {
            GoalType::Runway => $this->runway($user, $config, $tagIds, $today),
            GoalType::Streak => $this->streak($user, $config, $tagIds, $startedAt, $today),
            GoalType::Debt => $this->debt($budget, $user, $config, $amount, $tagIds, $startedAt, $today),
            GoalType::SavingsRate => $this->savingsRate($user, $config, $today),
            GoalType::Savings => [],
        };

        $result = array_merge($base, $result);

        if ($current === null && !$result['completed']) {
            $result['status'] = 'paused';
        }

        return $result;
    }

    /**
     * All-time balance of a set of account tags (with their sub-tags): initial balances + standard rows
     * (their tag share) + transfers in − transfers out (fees included), as in Analytics.
     *
     * @param list<int> $ids
     */
    public function accountBalance(User $user, array $ids): float
    {
        if ($ids === []) {
            return 0.0;
        }

        $balance = (float) Tag::withTrashed()->where('user_id', $user->id)->whereIn('id', $ids)->sum('initial_balance');
        $set = array_flip($ids);

        $rows = Transaction::query()
            ->where('user_id', $user->id)
            ->whereHas('tags', fn ($query) => $query->whereIn('tags.id', $ids))
            ->with('tags:id')
            ->get();

        foreach ($rows as $tx) {
            if ($tx->isTransfer()) {
                $from = TransferData::side($tx->tags, Transaction::LINK_FROM);
                $to = TransferData::side($tx->tags, Transaction::LINK_TO);

                if ($from !== null && isset($set[$from])) {
                    $balance -= TagSplits::debited($tx);
                }

                if ($to !== null && isset($set[$to])) {
                    $balance += TagSplits::received($tx);
                }
            }

            $balance += TagSplits::share($tx, $ids);
        }

        return round($balance, 2) + 0.0;
    }

    /**
     * Debt paid in [from, to] through the linked tags: expenses on category tags (net of refunds) and
     * transfers into account tags (net of transfers out). See the class doc.
     *
     * @param list<int> $tagIds
     */
    public function paidBetween(User $user, array $tagIds, CarbonImmutable $from, CarbonImmutable $to): float
    {
        if ($tagIds === [] || $from->greaterThan($to)) {
            return 0.0;
        }

        $ids = TagTree::for($user)->expand($tagIds);
        $accountIds = Tag::withTrashed()->where('user_id', $user->id)->whereIn('id', $ids)
            ->where('role', Tag::ROLE_ACCOUNT)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $categoryIds = array_values(array_diff($ids, $accountIds));
        $accounts = array_flip($accountIds);

        $rows = Transaction::query()
            ->where('user_id', $user->id)
            ->onDays($from, $to)
            ->whereHas('tags', fn ($query) => $query->whereIn('tags.id', $ids))
            ->with('tags:id')
            ->get();

        $paid = 0.0;

        foreach ($rows as $tx) {
            if ($tx->isTransfer()) {
                $source = TransferData::side($tx->tags, Transaction::LINK_FROM);
                $target = TransferData::side($tx->tags, Transaction::LINK_TO);

                if ($target !== null && isset($accounts[$target])) {
                    $paid += TagSplits::received($tx);
                }

                if ($source !== null && isset($accounts[$source])) {
                    $paid -= TagSplits::debited($tx);
                }

                continue;
            }

            if ($categoryIds !== []) {
                $paid -= TagSplits::share($tx, $categoryIds);
            }
        }

        return round($paid, 2) + 0.0;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<int> $tagIds
     * @return array<string, mixed>
     */
    private function runway(User $user, array $config, array $tagIds, CarbonImmutable $today): array
    {
        $targetMonths = (float) $config['target_months'];
        $lookback = (int) $config['lookback_months'];

        $accounts = $tagIds !== []
            ? $tagIds
            : $user->tags()->where('role', Tag::ROLE_ACCOUNT)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $from = $today->subMonthsNoOverflow($lookback)->addDay();
        $firstDay = Transaction::query()->where('user_id', $user->id)->standard()->min('at');

        if ($firstDay !== null) {
            $firstDate = CarbonImmutable::parse(substr((string) $firstDay, 0, 10));
            $from = $firstDate->greaterThan($from) ? $firstDate : $from;
        }

        $months = max(1.0, ((int) $from->diffInDays($today) + 1) / self::DAYS_PER_MONTH);
        $months = min((float) $lookback, $months);
        [, $expenses] = $this->incomeExpenses($this->rows($user, $from, $today));
        $burn = round($expenses / $months, 2);

        $currentAmount = $accounts === [] ? 0.0 : $this->accountBalance($user, TagTree::for($user)->expand($accounts));
        $targetAmount = round($targetMonths * $burn, 2);
        $currentMonths = $burn > 0 ? round($currentAmount / $burn, 1) : 0.0;
        $percent = $targetAmount > 0 ? max(0.0, min(100.0, round($currentAmount / $targetAmount * 100, 1))) : 0.0;
        $completed = $targetAmount > 0 && $currentAmount >= $targetAmount;

        return [
            'target' => $targetAmount,
            'saved' => $currentAmount,
            'remaining' => max(0.0, round($targetAmount - $currentAmount, 2)),
            'percent' => (int) floor($percent),
            'progress_percent' => $percent,
            'completed' => $completed,
            'status' => $completed ? 'completed' : ($burn > 0 ? 'in_progress' : 'no_data'),
            'target_months' => $targetMonths,
            'lookback_months' => $lookback,
            'current_months' => $currentMonths,
            'monthly_burn' => $burn,
            'current_amount' => $currentAmount,
            'target_amount' => $targetAmount,
            'account_tag_ids' => array_values($accounts),
            'all_accounts' => $tagIds === [],
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<int> $tagIds
     * @return array<string, mixed>
     */
    private function streak(User $user, array $config, array $tagIds, CarbonImmutable $start, CarbonImmutable $today): array
    {
        $targetDays = (int) $config['target_days'];
        $limit = (float) $config['daily_limit'];
        $ids = $tagIds === [] ? [] : TagTree::for($user)->expand($tagIds);

        /** @var array<string, float> $spent */
        $spent = [];

        if ($ids !== [] && !$start->greaterThan($today)) {
            $rows = Transaction::query()
                ->where('user_id', $user->id)
                ->standard()
                ->onDays($start, $today)
                ->whereHas('tags', fn ($query) => $query->whereIn('tags.id', $ids))
                ->with('tags:id')
                ->get();

            foreach ($rows as $tx) {
                $share = TagSplits::share($tx, $ids);

                if ($share < 0) {
                    $day = $tx->at->toDateString();
                    $spent[$day] = round(($spent[$day] ?? 0.0) - $share, 2);
                }
            }
        }

        $run = 0;
        $best = 0;
        $passed = 0;
        $todayPass = true;

        for ($day = $start; !$day->greaterThan($today); $day = $day->addDay()) {
            $pass = ($spent[$day->toDateString()] ?? 0.0) <= $limit + 0.004;
            $run = $pass ? $run + 1 : 0;
            $best = max($best, $run);
            $passed += $pass ? 1 : 0;
            $todayPass = $pass;
        }

        $currentStreak = $start->greaterThan($today) ? 0 : $run;
        $completed = $best >= $targetDays;

        // Mini strip: the challenge's days while they fit, else the last days through today.
        $length = max(7, min(30, $targetDays));
        $elapsed = $start->greaterThan($today) ? 0 : (int) $start->diffInDays($today) + 1;
        $stripStart = $elapsed <= $length ? $start : $today->subDays($length - 1);
        $recent = [];

        for ($i = 0; $i < $length; $i++) {
            $day = $stripStart->addDays($i);
            $key = $day->toDateString();
            $recent[] = [
                'date' => $key,
                'status' => $day->greaterThan($today) ? 'future' : ((($spent[$key] ?? 0.0) <= $limit + 0.004) ? 'pass' : 'fail'),
                'spent' => $spent[$key] ?? 0.0,
            ];
        }

        $percent = $completed ? 100.0 : ($targetDays > 0 ? min(100.0, round($currentStreak / $targetDays * 100, 1)) : 0.0);

        return [
            'target' => (float) $targetDays,
            'saved' => (float) $currentStreak,
            'remaining' => (float) max(0, $targetDays - $currentStreak),
            'percent' => (int) floor($percent),
            'progress_percent' => $percent,
            'completed' => $completed,
            'status' => match (true) {
                $completed => 'completed',
                $elapsed > 0 && !$todayPass => 'broken',
                default => 'in_progress',
            },
            'target_days' => $targetDays,
            'daily_limit' => $limit,
            'start_date' => $start->toDateString(),
            'current_streak' => $currentStreak,
            'best_streak' => $best,
            'days_passed' => $passed,
            'days_elapsed' => $elapsed,
            'is_completed' => $completed,
            'recent_days' => $recent,
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<int> $tagIds
     * @return array<string, mixed>
     */
    private function debt(Budget $budget, User $user, array $config, float $target, array $tagIds, CarbonImmutable $start, CarbonImmutable $today): array
    {
        $initial = (float) $config['initial_paid'];
        $tracked = $this->paidBetween($user, $tagIds, $start, $today);
        $paid = round($initial + $tracked, 2);
        $remaining = max(0.0, round($target - $paid, 2));
        $completed = $target > 0 && $paid >= $target;
        $percent = $target > 0 ? max(0.0, min(100.0, round($paid / $target * 100, 1))) : 0.0;

        $windowStart = $today->subDays(self::PACE_WINDOW_DAYS - 1);
        $windowStart = $windowStart->lessThan($start) ? $start : $windowStart;
        $windowPaid = $windowStart->equalTo($start) ? $tracked : $this->paidBetween($user, $tagIds, $windowStart, $today);
        $windowDays = max(self::MIN_PACE_DAYS, (int) $windowStart->diffInDays($today) + 1);
        $perDay = $windowPaid > 0 ? $windowPaid / $windowDays : 0.0;
        $projected = !$completed && $perDay > 0 ? $today->addDays((int) ceil($remaining / $perDay))->toDateString() : null;

        $deadline = $budget->target_date ? CarbonImmutable::parse($budget->target_date->toDateString()) : null;
        $daysLeft = $deadline ? (int) $today->diffInDays($deadline, false) : null;
        $overdue = $daysLeft !== null && $daysLeft < 0 && !$completed;
        $requiredAmount = null;
        $requiredPer = null;

        if ($deadline && !$completed && !$overdue && $remaining > 0) {
            $left = max(1, $daysLeft);
            $requiredPer = $left < self::WEEKLY_BELOW_DAYS ? 'week' : 'month';
            $units = $requiredPer === 'week' ? max(1.0, $left / 7) : $left / self::DAYS_PER_MONTH;
            $requiredAmount = round($remaining / $units, 2);
        }

        return [
            'target' => $target,
            'start_amount' => $initial,
            'contributed' => round($tracked, 2) + 0.0,
            'saved' => $paid,
            'remaining' => $remaining,
            'percent' => (int) floor($percent),
            'progress_percent' => $percent,
            'completed' => $completed,
            'status' => match (true) {
                $completed => 'completed',
                $deadline === null => 'in_progress',
                $overdue => 'behind',
                $projected !== null && $projected <= $deadline->toDateString() => 'on_track',
                default => 'behind',
            },
            'target_date' => $deadline?->toDateString(),
            'days_left' => $daysLeft === null ? null : max(0, $daysLeft),
            'overdue' => $overdue,
            'required_amount' => $requiredAmount,
            'required_per' => $requiredPer,
            'monthly_pace' => round($perDay * self::DAYS_PER_MONTH, 2),
            'projected_date' => $projected,
            'target_amount' => $target,
            'initial_paid' => $initial,
            'paid_amount' => $paid,
            'remaining_amount' => $remaining,
            'projected_payoff_date' => $projected,
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function savingsRate(User $user, array $config, CarbonImmutable $today): array
    {
        $target = (float) $config['target_rate'];
        $from = $today->startOfMonth()->subMonthsNoOverflow(self::HISTORY_MONTHS - 1);
        $byMonth = $this->rows($user, $from, $today)->groupBy(fn (Transaction $tx) => $tx->at->format('Y-m'));
        $history = [];

        for ($i = self::HISTORY_MONTHS - 1; $i >= 0; $i--) {
            $month = $today->startOfMonth()->subMonthsNoOverflow($i);
            [$income, $expenses] = $this->incomeExpenses($byMonth->get($month->format('Y-m'), collect()));
            $rate = $income > 0 ? round(($income - $expenses) / $income * 100, 1) : 0.0;
            $history[] = [
                'month' => $month->format('Y-m'),
                'label' => $month->format('M'),
                'income' => $income,
                'expenses' => $expenses,
                'rate' => $rate,
                'hit' => $income > 0 && $rate >= $target,
            ];
        }

        $now = end($history);
        $income = (float) $now['income'];
        $expenses = (float) $now['expenses'];
        $rate = (float) $now['rate'];
        $headroom = round($income * (1 - $target / 100) - $expenses, 2);
        $percent = $target > 0 ? max(0.0, min(100.0, round($rate / $target * 100, 1))) : 0.0;

        return [
            'target' => $target,
            'saved' => $rate,
            'remaining' => max(0.0, round($target - $rate, 1)),
            'percent' => (int) floor($percent),
            'progress_percent' => $percent,
            'completed' => false,
            'status' => match (true) {
                $income <= 0 => 'no_data',
                $rate >= $target => 'on_track',
                default => 'behind',
            },
            'target_rate' => $target,
            'period' => $now['month'],
            'income' => $income,
            'expenses' => $expenses,
            'saved_amount' => round($income - $expenses, 2),
            'current_rate' => $rate,
            'headroom_or_gap' => $headroom,
            'history' => $history,
            'months_hit' => count(array_filter($history, fn (array $m) => $m['hit'])),
        ];
    }

    /**
     * Income and expenses of standard rows (a categorised transfer fee is an expense).
     *
     * @param Collection<int, Transaction> $rows
     * @return array{0: float, 1: float}
     */
    private function incomeExpenses(Collection $rows): array
    {
        $income = 0.0;
        $expenses = 0.0;

        foreach ($rows as $tx) {
            if ($tx->isTransfer()) {
                $expenses += TagSplits::feeShare($tx);

                continue;
            }

            $amount = (float) $tx->amount;
            $amount >= 0 ? $income += $amount : $expenses -= $amount;
        }

        return [round($income, 2), round($expenses, 2)];
    }

    /**
     * The user's rows in [from, to]; transfers only come along for their categorised fee.
     *
     * @return Collection<int, Transaction>
     */
    private function rows(User $user, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Transaction::query()
            ->where('user_id', $user->id)
            ->onDays($from, $to)
            ->with('tags:id')
            ->get();
    }
}
