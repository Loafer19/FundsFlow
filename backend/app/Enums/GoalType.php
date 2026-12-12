<?php

namespace App\Enums;

/**
 * Kind of a goal (budgets.goal_type on rows with type = 'goal').
 *
 * The goal's open BudgetPeriod still holds its headline target in amount (target amount, months,
 * days or percent) and its linked tags; per-kind settings live in budgets.goal_config.
 */
enum GoalType: string
{
    /** Classic: reach a target amount through tagged contributions. */
    case Savings = 'savings';

    /** Emergency fund: account balances measured in months of average spending. */
    case Runway = 'runway';

    /** Challenge: N days in a row with spending on watched tags at or under a daily cap. */
    case Streak = 'streak';

    /** Debt payoff: a starting debt counted down to 0 by tracked payments. */
    case Debt = 'debt';

    /** Keep at least X% of each month's income unspent. */
    case SavingsRate = 'savings_rate';

    public function label(): string
    {
        return match ($this) {
            self::Savings => 'Savings',
            self::Runway => 'Runway',
            self::Streak => 'Streak',
            self::Debt => 'Debt payoff',
            self::SavingsRate => 'Savings rate',
        };
    }

    /** Whether target / saved / remaining in the progress array are money. */
    public function isMoney(): bool
    {
        return in_array($this, [self::Savings, self::Runway, self::Debt], true);
    }

    /** Whether the goal needs at least one linked tag. */
    public function requiresTags(): bool
    {
        return in_array($this, [self::Savings, self::Streak], true);
    }

    /**
     * Settings stored in goal_config, with their defaults.
     *
     * @return array<string, mixed>
     */
    public function configDefaults(): array
    {
        return match ($this) {
            self::Savings => [],
            self::Runway => ['target_months' => 6.0, 'lookback_months' => 3],
            self::Streak => ['target_days' => 14, 'daily_limit' => 0.0],
            self::Debt => ['initial_paid' => 0.0],
            self::SavingsRate => ['target_rate' => 20.0],
        };
    }

    /**
     * The config key that is the goal's headline target (mirrored in the period amount), or null
     * when the target is the period amount itself (savings, debt).
     */
    public function targetKey(): ?string
    {
        return match ($this) {
            self::Runway => 'target_months',
            self::Streak => 'target_days',
            self::SavingsRate => 'target_rate',
            default => null,
        };
    }

    /**
     * Clean config for this kind: known keys only, defaults filled, numbers normalised.
     *
     * @param null|array<string, mixed> $input
     * @param null|array<string, mixed> $stored current config (partial updates keep it)
     * @return null|array<string, mixed>
     */
    public function normalizeConfig(?array $input, ?array $stored = null): ?array
    {
        if ($this === self::Savings) {
            return null;
        }

        $config = array_merge($this->configDefaults(), $stored ?? [], array_intersect_key($input ?? [], $this->configDefaults()));

        return match ($this) {
            self::Runway => [
                'target_months' => round((float) $config['target_months'], 1),
                'lookback_months' => max(1, min(24, (int) $config['lookback_months'])),
            ],
            self::Streak => [
                'target_days' => max(1, (int) $config['target_days']),
                'daily_limit' => max(0.0, round((float) $config['daily_limit'], 2)),
            ],
            self::Debt => ['initial_paid' => max(0.0, round((float) $config['initial_paid'], 2))],
            self::SavingsRate => ['target_rate' => round((float) $config['target_rate'], 1)],
            default => null,
        };
    }
}
