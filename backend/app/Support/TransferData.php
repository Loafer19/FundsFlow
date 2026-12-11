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
 * monobank) gets the same rules.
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
