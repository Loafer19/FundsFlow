<?php

namespace App\Actions\Monobank;

use App\Actions\Transactions\CreateTransactionAction;
use App\Actions\Transactions\UpdateTransactionAction;
use App\Enums\TransactionSource;
use App\Models\MonobankAccount;
use App\Models\MonobankConnection;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Monobank\TransferDetector;
use Carbon\Carbon;

class ImportStatementItemAction
{
    public function __construct(
        private readonly CreateTransactionAction $createTransaction,
        private readonly UpdateTransactionAction $updateTransaction,
        private readonly ResolveMonobankTagsAction $resolveTags,
        private readonly NotifyMonobankImportAction $notifyImport,
    ) {}

    /**
     * @param array<string, mixed> $item
     * @return array{status: string, transaction: ?Transaction}
     */
    public function execute(
        User $user,
        MonobankConnection $connection,
        MonobankAccount $account,
        array $item,
        bool $notify,
        array $ownIbans,
        array $jarTitles,
        ?int $skipNewBefore = null,
    ): array {
        $externalId = isset($item['id']) ? (string) $item['id'] : '';

        if ($externalId === '') {
            return ['status' => 'skipped', 'transaction' => null];
        }

        if ($account->isJar() || !$account->isUah()) {
            return ['status' => 'skipped', 'transaction' => null];
        }

        $amount = round(((int) ($item['amount'] ?? 0)) / 100, 2);

        if (TransferDetector::isInternal($item, $ownIbans, $jarTitles)) {
            // Between two own accounts that both map to account tags: one transfer row. Otherwise skipped
            // (neither income nor an expense), as before.
            $pair = $amount != 0.0 ? $this->transferPair($user, $connection, $account, $item) : null;

            return $pair === null
                ? ['status' => 'skipped', 'transaction' => null]
                : $this->importTransfer($user, $connection, $account, $item, $amount, $pair, $notify, $skipNewBefore);
        }

        if ($amount == 0.0) {
            return ['status' => 'skipped', 'transaction' => null];
        }

        $note = $this->noteFrom($item);
        $existing = Transaction::query()
            ->where('user_id', $user->id)
            ->where('external_source', 'monobank')
            ->where('external_id', $externalId)
            ->first();

        if ($existing) {
            return $this->refreshExisting($user, $existing, $item, $amount);
        }

        if (!isset($item['time'])) {
            return ['status' => 'skipped', 'transaction' => null];
        }

        // Older than what we already fetched and not in the ledger: the user deleted it.
        if ($skipNewBefore !== null && (int) $item['time'] < $skipNewBefore) {
            return ['status' => 'skipped', 'transaction' => null];
        }

        $mcc = isset($item['mcc']) ? (int) $item['mcc'] : null;
        $tags = $this->resolveTags->execute($user, $note, $mcc, $account->tag_id);
        $at = Carbon::createFromTimestamp((int) $item['time'], $user->timezone())->format('Y-m-d H:i:s');

        $transaction = $this->createTransaction->execute($user, [
            'at' => $at,
            'amount' => $amount,
            'note' => $note,
            'tags' => $tags,
            'external_source' => 'monobank',
            'external_id' => $externalId,
            'external_meta' => $this->metaFrom($item, $account->mono_account_id),
        ], TransactionSource::Monobank);

        if ($notify) {
            $this->notifyImport->execute($user, $transaction, $connection);
        }

        return ['status' => 'created', 'transaction' => $transaction];
    }

    /**
     * The counterpart own account (matched by counterIban) when both sides are UAH accounts linked to two
     * different active account tags.
     *
     * @param array<string, mixed> $item
     * @return null|array{self_tag_id: int, counter_tag_id: int, counter: MonobankAccount}
     */
    private function transferPair(User $user, MonobankConnection $connection, MonobankAccount $account, array $item): ?array
    {
        $counterIban = self::iban($item['counterIban'] ?? null);

        if ($counterIban === '' || !$account->tag_id) {
            return null;
        }

        /** @var null|MonobankAccount $counter */
        $counter = $connection->accounts->first(
            fn (MonobankAccount $other) => (int) $other->id !== (int) $account->id && self::iban($other->iban) === $counterIban,
        );

        if (!$counter || !$counter->tag_id || !$counter->isUah() || (int) $counter->tag_id === (int) $account->tag_id) {
            return null;
        }

        $accounts = $user->tags()
            ->whereIn('id', [(int) $account->tag_id, (int) $counter->tag_id])
            ->where('role', Tag::ROLE_ACCOUNT)
            ->count();

        return $accounts === 2
            ? ['self_tag_id' => (int) $account->tag_id, 'counter_tag_id' => (int) $counter->tag_id, 'counter' => $counter]
            : null;
    }

    /**
     * Each side of an internal transfer shows up in its own account's statement. The outgoing item makes
     * the transfer; the incoming one is skipped so there is only one row — unless the sending account is
     * not synced (switched off or a jar), when the incoming item makes it instead.
     *
     * @param array<string, mixed> $item
     * @param array{self_tag_id: int, counter_tag_id: int, counter: MonobankAccount} $pair
     * @return array{status: string, transaction: ?Transaction}
     */
    private function importTransfer(
        User $user,
        MonobankConnection $connection,
        MonobankAccount $account,
        array $item,
        float $amount,
        array $pair,
        bool $notify,
        ?int $skipNewBefore,
    ): array {
        $counterSynced = $pair['counter']->enabled && !$pair['counter']->isJar();

        if ($amount > 0 && $counterSynced) {
            return ['status' => 'skipped', 'transaction' => null];
        }

        [$from, $to] = $amount < 0
            ? [$pair['self_tag_id'], $pair['counter_tag_id']]
            : [$pair['counter_tag_id'], $pair['self_tag_id']];
        $externalId = (string) $item['id'];

        $existing = Transaction::query()
            ->where('user_id', $user->id)
            ->where('external_source', 'monobank')
            ->where('external_id', $externalId)
            ->first();

        if ($existing) {
            return $this->refreshExisting($user, $existing, $item, $existing->isTransfer() ? abs($amount) : $amount);
        }

        if (!isset($item['time']) || ($skipNewBefore !== null && (int) $item['time'] < $skipNewBefore)) {
            return ['status' => 'skipped', 'transaction' => null];
        }

        $transaction = $this->createTransaction->execute($user, [
            'kind' => Transaction::KIND_TRANSFER,
            'at' => Carbon::createFromTimestamp((int) $item['time'], $user->timezone())->format('Y-m-d H:i:s'),
            'amount' => abs($amount),
            'from_tag_id' => $from,
            'to_tag_id' => $to,
            'note' => $this->noteFrom($item),
            'external_source' => 'monobank',
            'external_id' => $externalId,
            'external_meta' => $this->metaFrom($item, $account->mono_account_id),
        ], TransactionSource::Monobank);

        if ($notify) {
            $this->notifyImport->execute($user, $transaction, $connection);
        }

        return ['status' => 'created', 'transaction' => $transaction];
    }

    private static function iban(mixed $iban): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) ($iban ?? '')) ?? '');
    }

    /**
     * @param array<string, mixed> $item
     * @return array{status: string, transaction: Transaction}
     */
    private function refreshExisting(User $user, Transaction $existing, array $item, float $amount): array
    {
        $meta = $existing->external_meta ?? [];
        $meta['hold'] = (bool) ($item['hold'] ?? false);
        $changed = abs((float) $existing->amount - $amount) >= 0.005;

        if ($changed) {
            $this->updateTransaction->execute($user, $existing, ['amount' => $amount]);
        }

        $existing->external_meta = $meta;
        $existing->save();

        return [
            'status' => $changed ? 'updated' : 'duplicate',
            'transaction' => $existing->fresh()->load(['tags', 'attachments']),
        ];
    }

    /**
     * @param array<string, mixed> $item
     */
    private function noteFrom(array $item): string
    {
        $parts = [];
        $description = trim((string) ($item['description'] ?? ''));

        if ($description !== '') {
            $parts[] = $description;
        }

        $comment = trim((string) ($item['comment'] ?? ''));

        if ($comment !== '' && $comment !== $description) {
            $parts[] = $comment;
        }

        if ($parts === []) {
            $counter = trim((string) ($item['counterName'] ?? ''));

            if ($counter !== '') {
                $parts[] = $counter;
            }
        }

        $note = mb_substr(implode(' · ', $parts), 0, 255);

        return $note !== '' ? $note : 'Monobank';
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function metaFrom(array $item, string $accountId): array
    {
        return [
            'mcc' => isset($item['mcc']) ? (int) $item['mcc'] : null,
            'hold' => (bool) ($item['hold'] ?? false),
            'account' => $accountId,
            'currencyCode' => $item['currencyCode'] ?? null,
            'counterIban' => $item['counterIban'] ?? null,
            'counterName' => $item['counterName'] ?? null,
        ];
    }
}
