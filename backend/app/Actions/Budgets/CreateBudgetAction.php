<?php

namespace App\Actions\Budgets;

use App\Enums\BudgetLength;
use App\Enums\BudgetType;
use App\Enums\GoalType;
use App\Models\Budget;
use App\Models\User;
use App\Support\BudgetScope;
use App\Support\TagIds;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CreateBudgetAction
{
    /**
     * @param array<string, mixed> $data
     */
    public function execute(User $user, array $data): Budget
    {
        Gate::forUser($user)->authorize('create', Budget::class);

        $type = BudgetType::tryFrom((string) ($data['type'] ?? '')) ?? BudgetType::Limit;
        $scope = $type === BudgetType::Limit
            ? BudgetScope::normalize($user, is_array($data['scope'] ?? null) ? $data['scope'] : null)
            : null;

        $tagIds = $scope === null
            ? TagIds::forSync($user, is_array($data['tag_ids'] ?? null) ? $data['tag_ids'] : [])
            : [];

        $goalType = $type === BudgetType::Goal
            ? (GoalType::tryFrom((string) ($data['goal_type'] ?? '')) ?? GoalType::Savings)
            : null;

        // Runway (all accounts by default), debt and savings-rate goals may link no tags.
        if ($scope === null && $tagIds === [] && ($goalType === null || $goalType->requiresTags())) {
            throw ValidationException::withMessages(['tag_ids' => 'Pick at least one existing tag.']);
        }

        if ($type === BudgetType::Goal) {
            return $this->createGoal($user, $data, $goalType === GoalType::SavingsRate ? [] : $tagIds, $goalType ?? GoalType::Savings);
        }

        // Default: calendar weeks/months/years (anchor null) from the start of the current
        // one, so spending already made this period counts. An explicit start_date anchors the
        // grid there (monthly from the 15th runs 15th → 14th; a calendar boundary stays null).
        // Legacy align_to_calendar=false without a start date starts today, anchored to today.
        $length = BudgetLength::from($data['length']);
        $startDate = $data['start_date'] ?? null;

        if ($startDate === null && array_key_exists('align_to_calendar', $data) && !$data['align_to_calendar']) {
            $startDate = $user->todayDateString();
        }

        $startsAt = $startDate ?? $length->calendarStart($user->nowInTimezone())->toDateString();

        $budget = $user->budgets()->create([
            'title' => $data['title'] ?? null,
            'anchor_date' => $length->anchorFor($startDate),
        ]);

        $period = $budget->periods()->create([
            'amount' => $data['amount'],
            'length' => $data['length'],
            'scope' => $scope,
            'starts_at' => $startsAt,
            'ends_at' => null,
        ]);

        if ($tagIds !== []) {
            $period->tags()->sync($tagIds);
        }

        return $budget->load('periods.tags');
    }

    /**
     * A goal is one budget row (deadline, start amount) with a single open
     * period from start_date (default today): amount = target, tags = contribution tags. The
     * period length is a stored placeholder that goals ignore. Expanded kinds keep their settings in
     * goal_config and mirror their headline target (months, days, percent) in the period amount.
     *
     * @param array<string, mixed> $data
     * @param list<int> $tagIds
     */
    private function createGoal(User $user, array $data, array $tagIds, GoalType $goalType): Budget
    {
        $config = $goalType->normalizeConfig(is_array($data['goal_config'] ?? null) ? $data['goal_config'] : []);
        $key = $goalType->targetKey();
        $classicDates = in_array($goalType, [GoalType::Savings, GoalType::Debt], true);

        $budget = $user->budgets()->create([
            'title' => $data['title'] ?? null,
            'type' => BudgetType::Goal,
            'goal_type' => $goalType,
            'goal_config' => $config,
            'target_date' => $classicDates ? ($data['target_date'] ?? null) : null,
            'start_amount' => $goalType === GoalType::Savings ? ($data['start_amount'] ?? null) : null,
        ]);

        $period = $budget->periods()->create([
            'amount' => $key !== null ? $config[$key] : $data['amount'],
            'length' => BudgetLength::Month->value,
            'starts_at' => $data['start_date'] ?? $user->todayDateString(),
            'ends_at' => null,
        ]);

        $period->tags()->sync($tagIds);

        return $budget->load('periods.tags');
    }
}
