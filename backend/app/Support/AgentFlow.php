<?php

namespace App\Support;

use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Numbers the assistant reports (month summary, period comparison, charts, PDF report), counted the
 * same way as Analytics "My cards" (DashboardCardData) and the web app (transfers.js / splits.js):
 *
 * - Transfers between accounts are neither income nor expenses, except a fee with a category
 *   (fee_tag_id), which counts as an expense of that category (TagSplits::feeRows()).
 * - A split transaction gives each tag (and its parents) only that tag's part (TagSplits::share()).
 * - Account tags are not categories: they never appear in per-tag breakdowns.
 */
final class AgentFlow
{
    /**
     * Standard rows plus categorised transfer fees as expense rows.
     *
     * @param iterable<Transaction> $transactions loaded with tags
     * @return Collection<int, Transaction>
     */
    public static function rows(iterable $transactions): Collection
    {
        $all = collect($transactions);
        $standard = $all->reject(fn (Transaction $tx): bool => $tx->isTransfer())->values();
        $fees = TagSplits::feeRows($all->filter(fn (Transaction $tx): bool => $tx->isTransfer()));

        return $fees->isEmpty() ? $standard : $standard->concat($fees)->values();
    }

    /**
     * @param Collection<int, Transaction> $rows flow rows (see rows())
     * @return array{income: float, expenses: float}
     */
    public static function totals(Collection $rows): array
    {
        return [
            'income' => round((float) $rows->filter(fn (Transaction $tx) => (float) $tx->amount > 0)->sum('amount'), 2),
            'expenses' => round((float) $rows->filter(fn (Transaction $tx) => (float) $tx->amount < 0)->sum('amount'), 2),
        ];
    }

    /** @return array<int, true> account tag id => true */
    public static function accountIds(User $user): array
    {
        return array_fill_keys(
            $user->tags()->withTrashed()->where('role', Tag::ROLE_ACCOUNT)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            true,
        );
    }

    /**
     * Amounts per top-level category tag (child tags included, once per top-level tag), as positive
     * numbers for expenses or income.
     *
     * @param iterable<Transaction> $rows flow rows
     * @param array<int, true> $accounts
     * @return array<int|string, array{id: null|int, label: string, emoji: string, title: string, amount: float, count: int}>
     */
    public static function byRootTag(TagTree $tree, iterable $rows, array $accounts, bool $income = false): array
    {
        $out = [];

        foreach ($rows as $tx) {
            $amount = (float) $tx->amount;

            if ($income ? $amount <= 0 : $amount >= 0) {
                continue;
            }

            if ($tx->tags->isEmpty()) {
                self::add($out, 'untagged', null, 'Untagged', '🏷️', 'Untagged', abs($amount));

                continue;
            }

            // Each category tag and the tags below its top-level parent.
            $under = [];

            foreach ($tx->tags as $tag) {
                $id = (int) $tag->id;

                if (isset($accounts[$id]) || ($tag->pivot?->role !== null && $tag->pivot?->role !== Transaction::LINK_FEE)) {
                    continue;
                }

                $root = $tree->rootOf($id);

                if (isset($accounts[$root])) {
                    continue;
                }
                $under[$root][$id] = $id;
            }

            foreach ($under as $root => $ids) {
                $share = abs(TagSplits::share($tx, array_values($ids)));

                if ($share <= 0) {
                    continue;
                }
                $meta = $tree->meta((int) $root);
                self::add($out, (int) $root, (int) $root, $tree->label((int) $root), (string) $meta['emoji'], (string) $meta['title'], $share);
            }
        }

        return $out;
    }

    /**
     * @param array<int|string, array<string, mixed>> $out
     */
    private static function add(array &$out, int|string $key, ?int $id, string $label, string $emoji, string $title, float $amount): void
    {
        $out[$key] ??= ['id' => $id, 'label' => $label, 'emoji' => $emoji, 'title' => $title, 'amount' => 0.0, 'count' => 0];
        $out[$key]['amount'] += $amount;
        $out[$key]['count']++;
    }
}
