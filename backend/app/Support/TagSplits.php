<?php

namespace App\Support;

use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Per-tag amounts on tag_transaction (the link's amount), one convention everywhere:
 *
 * - Link amounts are always POSITIVE magnitudes; the direction comes from the transaction
 *   (a standard row's sign, a transfer's side).
 * - Category split (kind = standard): every non-account tag on the row carries its part
 *   (role null, amount > 0), at least two of them, together at most |transaction amount|; what is
 *   left is unassigned. Without a split all link amounts are null (the whole amount counts for
 *   each tag, as before).
 * - Transfer (kind = transfer): with a fee or a different received amount, the 'from' link holds the
 *   total that left the account (sent + fee) and the 'to' link what arrived; otherwise both are null.
 *   The transaction amount stays what was sent. A fee may carry a category tag (role 'fee', amount =
 *   fee): that fee then counts as an expense of the category in totals, limits and charts.
 *
 * What a tag (with its sub-tags, as a set of ids) gets from a row: share() / feeShare().
 */
final class TagSplits
{
    public const MAX_PARTS = 50;

    /** Category tags with their own part of a standard row: tag id => amount (positive). */
    public static function parts(Transaction $tx): array
    {
        if ($tx->isTransfer()) {
            return [];
        }

        $parts = [];

        foreach ($tx->tags as $tag) {
            if ($tag->pivot?->role === null && $tag->pivot?->amount !== null) {
                $parts[(int) $tag->id] = round((float) $tag->pivot->amount, 2);
            }
        }

        return $parts;
    }

    public static function isSplit(Transaction $tx): bool
    {
        return self::parts($tx) !== [];
    }

    /**
     * Signed contribution of a standard row to a tag set (a tag with its sub-tags): the whole amount
     * when a matching tag has no part of its own (an unsplit row, an account), otherwise the matching
     * parts (at most the whole amount). 0 when no tag matches; transfers contribute only their fee
     * (see feeShare()).
     *
     * @param array<int, mixed>|Collection<int, int> $ids tag ids
     */
    public static function share(Transaction $tx, array|Collection $ids): float
    {
        $ids = array_flip(array_map('intval', $ids instanceof Collection ? $ids->all() : $ids));

        if ($tx->isTransfer()) {
            return -self::feeShare($tx, array_keys($ids));
        }

        $amount = (float) $tx->amount;
        $sum = 0.0;
        $matched = false;

        foreach ($tx->tags as $tag) {
            // A fee row (feeRows()) carries its category with role 'fee'; transfer sides never count here.
            $role = $tag->pivot?->role;

            if (!isset($ids[(int) $tag->id]) || ($role !== null && $role !== Transaction::LINK_FEE)) {
                continue;
            }

            $matched = true;

            if ($tag->pivot->amount === null) {
                return $amount;
            }

            $sum += (float) $tag->pivot->amount;
        }

        if (!$matched) {
            return 0.0;
        }

        return round(min(abs($amount), $sum) * ($amount < 0 ? -1 : 1), 2);
    }

    /** Fee of a transfer (what left the 'from' account on top of the amount sent), 0 without one. */
    public static function fee(Transaction $tx): float
    {
        if (!$tx->isTransfer()) {
            return 0.0;
        }

        $from = self::link($tx, Transaction::LINK_FROM);

        return $from?->pivot?->amount !== null ? max(0.0, round((float) $from->pivot->amount - (float) $tx->amount, 2)) : 0.0;
    }

    /** What arrived on the 'to' account of a transfer. */
    public static function received(Transaction $tx): float
    {
        $to = self::link($tx, Transaction::LINK_TO);

        return $to?->pivot?->amount !== null ? (float) $to->pivot->amount : (float) $tx->amount;
    }

    /** What left the 'from' account of a transfer (sent + fee). */
    public static function debited(Transaction $tx): float
    {
        $from = self::link($tx, Transaction::LINK_FROM);

        return $from?->pivot?->amount !== null ? (float) $from->pivot->amount : (float) $tx->amount;
    }

    /** The fee's category tag on a transfer, if any. */
    public static function feeTag(Transaction $tx): ?Tag
    {
        return $tx->isTransfer() ? self::link($tx, Transaction::LINK_FEE) : null;
    }

    /**
     * The categorised fee of a transfer that falls in the tag set (positive), 0 otherwise. Pass null
     * for any fee category.
     *
     * @param null|array<int, int> $ids
     */
    public static function feeShare(Transaction $tx, ?array $ids = null): float
    {
        $tag = self::feeTag($tx);

        if (!$tag || $tag->pivot?->amount === null || ($ids !== null && !in_array((int) $tag->id, $ids, true))) {
            return 0.0;
        }

        return round((float) $tag->pivot->amount, 2);
    }

    /**
     * Categorised transfer fees as expense rows (not saved): amount −fee, the fee's category as the only
     * tag (its link amount = the fee), the transfer's date. Totals, limits and charts that skip transfers
     * add these, so a fee is spending of its category while the transfer itself stays out.
     *
     * @param iterable<Transaction> $transfers loaded with tags
     * @return Collection<int, Transaction>
     */
    public static function feeRows(iterable $transfers): Collection
    {
        $rows = collect();

        foreach ($transfers as $tx) {
            $fee = self::feeShare($tx);

            if ($fee <= 0) {
                continue;
            }

            $row = new Transaction;
            $row->forceFill([
                'id' => $tx->id,
                'user_id' => $tx->user_id,
                'at' => $tx->at,
                'amount' => -$fee,
                'kind' => Transaction::KIND_STANDARD,
                'note' => $tx->note,
                'source' => $tx->source,
                'transaction_type_id' => null,
                'data' => [],
            ]);
            $row->setRelation('tags', collect([self::feeTag($tx)]));
            $rows->push($row);
        }

        return $rows;
    }

    /**
     * Pivot rows for a standard row's tags with the split applied. $splits: null keeps no split; a list
     * of {tag_id, amount}. Every non-account tag must get a positive part, at least two, together at
     * most |amount|; account tags never carry a part.
     *
     * @param list<int> $tagIds tags the row will carry
     * @param null|array<int|string, mixed> $splits
     * @return array<int, array{role: null, amount: null|float}>
     */
    public static function links(User $user, array $tagIds, ?array $splits, float $amount): array
    {
        $links = [];

        foreach ($tagIds as $id) {
            $links[(int) $id] = ['role' => null, 'amount' => null];
        }

        if ($splits === null || $splits === []) {
            return $links;
        }

        $errors = [];
        $parts = [];

        foreach (array_values($splits) as $i => $split) {
            $id = is_array($split) && is_numeric($split['tag_id'] ?? null) ? (int) $split['tag_id'] : null;
            $value = is_array($split) ? ($split['amount'] ?? null) : null;

            if ($id === null || !isset($links[$id])) {
                $errors["splits.{$i}.tag_id"] = ['A split part must be one of the transaction\'s tags.'];

                continue;
            }

            if (isset($parts[$id])) {
                $errors["splits.{$i}.tag_id"] = ['Each tag can appear in a split only once.'];

                continue;
            }

            if (!is_numeric($value) || round((float) $value, 2) < 0.01) {
                $errors["splits.{$i}.amount"] = ['A split amount must be greater than 0.'];

                continue;
            }

            $parts[$id] = round((float) $value, 2);
        }

        $accounts = $user->tags()->withTrashed()->whereIn('id', array_keys($links))->where('role', Tag::ROLE_ACCOUNT)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $categories = array_values(array_diff(array_keys($links), $accounts));

        if ($errors === []) {
            if (array_intersect(array_keys($parts), $accounts) !== []) {
                $errors['splits'] = ['Only category tags can be split, not accounts.'];
            } elseif (count($categories) < 2) {
                $errors['splits'] = ['A split needs at least two category tags.'];
            } elseif (array_diff($categories, array_keys($parts)) !== []) {
                $errors['splits'] = ['Enter an amount for every category tag in the split.'];
            } elseif (round(array_sum($parts), 2) > round(abs($amount), 2)) {
                $errors['splits'] = ['The split amounts add up to more than the transaction amount.'];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($parts as $id => $value) {
            $links[$id]['amount'] = $value;
        }

        return $links;
    }

    /** The current split as API input ({tag_id, amount} list), or null. */
    public static function current(Transaction $tx): ?array
    {
        $parts = self::parts($tx);

        return $parts === [] ? null : array_map(fn ($id, $amount) => ['tag_id' => $id, 'amount' => $amount], array_keys($parts), $parts);
    }

    private static function link(Transaction $tx, string $role): ?Tag
    {
        foreach ($tx->tags as $tag) {
            if ($tag->pivot?->role === $role) {
                return $tag;
            }
        }

        return null;
    }
}
