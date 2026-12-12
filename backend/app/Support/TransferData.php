<?php

namespace App\Support;

use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * A transfer moves money between two account tags: one transaction row (kind = 'transfer') with a positive
 * amount and two tag links, role 'from' and role 'to'. It carries no other tags and no transaction type.
 * Validated here rather than in a form request so every caller (web, MCP, assistant, Telegram, recurring,
 * monobank) gets the same rules. A transfer may also carry a fee (with an optional category tag, role 'fee') and
 * a different received amount (currency exchange); link amounts follow TagSplits.
 */
final class TransferData
{
    public const MAX_AMOUNT = 9_999_999_999.99;

    /**
     * @param array<string, mixed> $input
     */
    public static function requested(array $input): bool
    {
        return ($input['kind'] ?? null) === Transaction::KIND_TRANSFER;
    }

    /**
     * Resolve and check the two accounts and the amount. On an edit, $current holds the stored sides and
     * amount: a side left out keeps its tag, and a tag already on the transfer stays valid even if it has
     * since been archived or turned back into a category.
     *
     * @param array<string, mixed> $input from_tag_id, to_tag_id, amount, tags
     * @param array{from?: ?int, to?: ?int, amount?: ?float} $current
     * @return array{from: int, to: int, amount: float}
     */
    public static function resolve(User $user, array $input, array $current = []): array
    {
        $errors = [];
        $kept = array_values(array_filter([$current['from'] ?? null, $current['to'] ?? null]));

        if (array_filter((array) ($input['tags'] ?? []), fn ($id) => $id !== null && $id !== '') !== []) {
            $errors['tags'] = ['A transfer has no other tags: set from_tag_id and to_tag_id.'];
        }

        $from = self::id($input, 'from_tag_id') ?? ($current['from'] ?? null);
        $to = self::id($input, 'to_tag_id') ?? ($current['to'] ?? null);

        $amount = array_key_exists('amount', $input) && $input['amount'] !== null && $input['amount'] !== ''
            ? $input['amount']
            : ($current['amount'] ?? null);

        if ($amount === null) {
            $errors['amount'] = ['Amount is required!'];
        } elseif (!is_numeric($amount) || (float) $amount < 0.01) {
            $errors['amount'] = ['A transfer amount must be greater than 0.'];
        } elseif ((float) $amount > self::MAX_AMOUNT) {
            $errors['amount'] = ['The amount is too large.'];
        }

        $tags = $user->tags()->withTrashed()->whereIn('id', array_filter([$from, $to]))->get()->keyBy('id');

        foreach (['from_tag_id' => $from, 'to_tag_id' => $to] as $key => $id) {
            $label = $key === 'from_tag_id' ? 'the account the money leaves' : 'the account the money goes to';

            if ($id === null) {
                $errors[$key] = ["Pick {$label}."];

                continue;
            }

            /** @var null|Tag $tag */
            $tag = $tags->get($id);

            if (!$tag) {
                $errors[$key] = ['The selected tag is invalid.'];
            } elseif (!in_array($id, $kept, true) && ($tag->trashed() || !$tag->isAccount())) {
                $errors[$key] = [$tag->trashed()
                    ? 'This account is archived.'
                    : 'Only an account tag can send or receive a transfer.'];
            }
        }

        if ($from !== null && $from === $to) {
            $errors['to_tag_id'] = ['Pick two different accounts.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['from' => (int) $from, 'to' => (int) $to, 'amount' => round((float) $amount, 2)];
    }

    /**
     * Fee, received amount and fee category of a transfer of $amount. On an edit, keys left out keep $current;
     * a received amount equal to the amount sent is no exchange (null). A fee category needs a fee: when the fee
     * goes back to 0 a kept category drops off, an explicitly sent one is an error.
     *
     * @param array<string, mixed> $input fee, received_amount, fee_tag_id
     * @param array{fee?: float, received?: ?float, fee_tag?: ?int} $current
     * @return array{fee: float, received: ?float, fee_tag: ?int}
     */
    public static function extras(User $user, array $input, float $amount, array $current = []): array
    {
        $errors = [];
        $blank = fn ($value) => $value === null || $value === '';

        $fee = array_key_exists('fee', $input) ? ($blank($input['fee']) ? 0.0 : $input['fee']) : ($current['fee'] ?? 0.0);

        if (!is_numeric($fee) || (float) $fee < 0) {
            $errors['fee'] = ['A fee cannot be negative.'];
            $fee = 0.0;
        } elseif ((float) $fee > self::MAX_AMOUNT) {
            $errors['fee'] = ['The fee is too large.'];
        }

        $fee = round((float) $fee, 2);

        $received = array_key_exists('received_amount', $input)
            ? ($blank($input['received_amount']) ? null : $input['received_amount'])
            : ($current['received'] ?? null);

        if ($received !== null) {
            if (!is_numeric($received) || (float) $received < 0.01) {
                $errors['received_amount'] = ['The received amount must be greater than 0.'];
                $received = null;
            } elseif ((float) $received > self::MAX_AMOUNT) {
                $errors['received_amount'] = ['The received amount is too large.'];
            } else {
                $received = round((float) $received, 2);
                $received = abs($received - $amount) < 0.005 ? null : $received;
            }
        }

        $explicitTag = array_key_exists('fee_tag_id', $input);
        $feeTag = $explicitTag ? self::id($input, 'fee_tag_id') : ($current['fee_tag'] ?? null);

        if ($feeTag !== null && $fee <= 0) {
            if ($explicitTag && !isset($errors['fee'])) {
                $errors['fee'] = ['Enter the fee to give it a category.'];
            }

            $feeTag = null;
        }

        if ($feeTag !== null) {
            /** @var null|Tag $tag */
            $tag = $user->tags()->withTrashed()->find($feeTag);
            $kept = $feeTag === ($current['fee_tag'] ?? null);

            if (!$tag) {
                $errors['fee_tag_id'] = ['The selected tag is invalid.'];
            } elseif ($tag->isAccount()) {
                $errors['fee_tag_id'] = ['A fee category must be a category, not an account.'];
            } elseif ($tag->trashed() && !$kept) {
                $errors['fee_tag_id'] = ['This tag is archived.'];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['fee' => $fee, 'received' => $received, 'fee_tag' => $feeTag];
    }

    /**
     * The stored fee, received amount and fee category of a transfer (loaded with tags), as extras() input.
     *
     * @return array{fee: float, received: ?float, fee_tag: ?int}
     */
    public static function currentExtras(Transaction $transaction): array
    {
        $received = TagSplits::received($transaction);

        return [
            'fee' => TagSplits::fee($transaction),
            'received' => abs($received - (float) $transaction->amount) < 0.005 ? null : $received,
            'fee_tag' => TagSplits::feeTag($transaction)?->id !== null ? (int) TagSplits::feeTag($transaction)->id : null,
        ];
    }

    /**
     * Pivot rows of a transfer with its extras: with a fee or an exchange, 'from' holds the total that left
     * (amount + fee) and 'to' what arrived; a categorised fee adds its tag (role 'fee', amount = fee).
     * A plain transfer keeps null link amounts.
     *
     * @param array{fee: float, received: ?float, fee_tag: ?int} $extras
     * @return array<int, array{role: string, amount: null|float}>
     */
    public static function transferLinks(int $from, int $to, float $amount, array $extras): array
    {
        $explicit = $extras['fee'] > 0 || $extras['received'] !== null;
        $links = [
            $from => ['role' => Transaction::LINK_FROM, 'amount' => $explicit ? round($amount + $extras['fee'], 2) : null],
            $to => ['role' => Transaction::LINK_TO, 'amount' => $explicit ? ($extras['received'] ?? $amount) : null],
        ];

        if ($extras['fee'] > 0 && $extras['fee_tag'] !== null) {
            $links[$extras['fee_tag']] = ['role' => Transaction::LINK_FEE, 'amount' => $extras['fee']];
        }

        return $links;
    }

    /**
     * Pivot rows for tags()->attach() / sync(). Recurring rule links have a role only.
     *
     * @return array<int, array<string, null|string>>
     */
    public static function links(int $from, int $to, bool $withAmount = true): array
    {
        $extra = $withAmount ? ['amount' => null] : [];

        return [
            $from => ['role' => Transaction::LINK_FROM, ...$extra],
            $to => ['role' => Transaction::LINK_TO, ...$extra],
        ];
    }

    /**
     * Tag id on a side ('from' / 'to') of a loaded tag relation whose pivot carries the role.
     *
     * @param iterable<Tag> $tags
     */
    public static function side(iterable $tags, string $side): ?int
    {
        foreach ($tags as $tag) {
            if ($tag->pivot?->role === $side) {
                return (int) $tag->id;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function id(array $input, string $key): ?int
    {
        $value = $input[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
