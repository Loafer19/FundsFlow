<?php

namespace App\Support;

use App\Models\User;

/**
 * Plain-text lines describing savings goal progress (Telegram card, PDF report).
 * Input is the array from CalculateGoalProgressAction::execute().
 */
final class GoalSummary
{
    /**
     * @param array<string, mixed> $p
     * @return list<string>
     */
    public static function lines(User $user, array $p): array
    {
        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);
        $kind = (string) ($p['goal_type'] ?? 'savings');

        if ($kind !== 'savings' && $kind !== 'debt') {
            return self::kindLines($user, $kind, $p);
        }

        if ($kind === 'debt') {
            $lines = ['Paid ' . $money((float) $p['saved']) . ' of ' . $money((float) $p['target'])];

            if ($p['completed']) {
                $lines[] = '✅ Paid off';

                return $lines;
            }

            $lines[] = $money((float) $p['remaining']) . ' left';

            if ((float) $p['monthly_pace'] > 0) {
                $lines[] = 'Pace ~' . $money((float) $p['monthly_pace']) . '/mo'
                    . ($p['projected_date'] ? ' · paid off by ' . UserFormatter::formatDate($user, $p['projected_date']) : '');
            }

            return $lines;
        }
        $lines = ['Saved ' . $money((float) $p['saved']) . ' of ' . $money((float) $p['target'])];

        if ($p['completed']) {
            $lines[] = '✅ Completed';

            return $lines;
        }

        $left = $money((float) $p['remaining']) . ' left';
        $lines[] = in_array($p['status'], ['on_track', 'behind', 'paused'], true)
            ? $left . ' · ' . self::statusLabel($p['status'])
            : $left;

        if ($p['target_date']) {
            $deadline = 'Deadline ' . UserFormatter::formatDate($user, $p['target_date']);

            if ($p['overdue']) {
                $deadline .= ' (passed)';
            } elseif ($p['days_left'] === 0) {
                $deadline .= ' · due today';
            } else {
                $deadline .= ' · ' . $p['days_left'] . ' ' . ($p['days_left'] === 1 ? 'day' : 'days') . ' left';

                if ($p['required_amount'] !== null) {
                    $deadline .= ' · need ~' . $money((float) $p['required_amount']) . '/' . $p['required_per'];
                }
            }
            $lines[] = $deadline;
        }

        if ((float) $p['monthly_pace'] > 0) {
            $pace = 'Pace ~' . $money((float) $p['monthly_pace']) . '/mo';
            $lines[] = $p['projected_date']
                ? $pace . ' · done by ' . UserFormatter::formatDate($user, $p['projected_date'])
                : $pace;
        } else {
            $lines[] = (float) $p['contributed'] > 0 ? 'No contributions in the last 3 months' : 'No contributions yet';
        }

        if (!empty($p['started_at']) && $p['started_at'] < $user->todayDateString()) {
            $lines[] = 'Counting since ' . UserFormatter::formatDate($user, $p['started_at']);
        }

        return $lines;
    }

    /**
     * "saved / target" for one-line lists (digest, rich cards), in the goal's own unit.
     *
     * @param array<string, mixed> $p
     */
    public static function headline(User $user, array $p): string
    {
        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);

        return match ((string) ($p['goal_type'] ?? 'savings')) {
            'runway' => number_format((float) $p['current_months'], 1) . ' / ' . number_format((float) $p['target_months'], 1) . ' mo',
            'streak' => $p['current_streak'] . ' / ' . $p['target_days'] . ' days',
            'savings_rate' => number_format((float) $p['current_rate'], 1) . '% / ' . number_format((float) $p['target_rate'], 1) . '%',
            default => $money((float) $p['saved']) . ' / ' . $money((float) $p['target']),
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'completed' => 'completed',
            'on_track' => 'on track',
            'behind' => 'behind',
            'paused' => 'paused',
            'broken' => 'streak broken',
            'no_data' => 'no data yet',
            default => 'in progress',
        };
    }

    /**
     * @param array<string, mixed> $p
     * @return list<string>
     */
    private static function kindLines(User $user, string $kind, array $p): array
    {
        $money = fn (float $v): string => UserFormatter::formatMoney($user, $v);
        $lines = [self::headline($user, $p)];

        if ($kind === 'runway') {
            $lines[] = 'Balance ' . $money((float) $p['current_amount']) . ' of ' . $money((float) $p['target_amount']);
            $lines[] = 'Burn ~' . $money((float) $p['monthly_burn']) . '/mo (last ' . $p['lookback_months'] . ' mo)';
        } elseif ($kind === 'streak') {
            $lines[] = 'Best streak ' . $p['best_streak'] . ' · ' . ((float) $p['daily_limit'] > 0 ? 'cap ' . $money((float) $p['daily_limit']) . '/day' : 'no spending');

            if ($p['status'] === 'broken') {
                $lines[] = 'Streak broken today';
            }
        } elseif ($kind === 'savings_rate') {
            $gap = (float) $p['headroom_or_gap'];
            $lines[] = $gap >= 0 ? $money($gap) . ' left to spend this month' : $money(-$gap) . ' over to hit the target';
            $lines[] = 'Hit ' . $p['months_hit'] . ' of the last ' . count($p['history']) . ' months';
        }

        if ($p['completed']) {
            $lines[] = '✅ Completed';
        }

        return $lines;
    }
}
