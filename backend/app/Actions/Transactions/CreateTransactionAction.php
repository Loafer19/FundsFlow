<?php

namespace App\Actions\Transactions;

use App\Enums\TransactionSource;
use App\Events\TransactionsChanged;
use App\Models\Transaction;
use App\Models\User;
use App\Support\TagIds;
use App\Support\TagSplits;
use App\Support\TransactionTypeData;
use App\Support\TransferData;
use App\Support\UserAnalytics;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class CreateTransactionAction
{
    /**
     * @param array<string, mixed> $data
     */
    public function execute(User $user, array $data, TransactionSource $source, bool $requireAllFields = true, bool $allowArchivedType = false): Transaction
    {
        Gate::forUser($user)->authorize('create', Transaction::class);

        if (TransferData::requested($data)) {
            return $this->createTransfer($user, $data, $source, $allowArchivedType);
        }

        // Type, field values and the amount a computed field fills; the type's default tags join in
        // unless the client already showed them as editable picks (default_tags=false, the web form).
        $typed = TransactionTypeData::forCreate($user, $data, $requireAllFields, $allowArchivedType);
        $defaultTags = (bool) ($data['default_tags'] ?? true) ? $typed['tag_ids'] : [];
        $splits = $data['splits'] ?? null;
        unset($data['transaction_type_id'], $data['data'], $data['add_options'], $data['default_tags'], $data['from_tag_id'], $data['to_tag_id'], $data['splits'], $data['fee'], $data['received_amount'], $data['fee_tag_id']);
        $data['amount'] = $typed['amount'];
        $data['kind'] = Transaction::KIND_STANDARD;

        if ($typed['transaction_type_id'] !== null) {
            $data['transaction_type_id'] = $typed['transaction_type_id'];
            $data['data'] = $typed['data'];
        }

        $tags = TagIds::forSync($user, array_values(array_unique([...array_map('intval', (array) ($data['tags'] ?? [])), ...$defaultTags])));
        unset($data['tags']);

        // Category split: each category tag's part of the amount (positive), validated before saving.
        $links = TagSplits::links($user, $tags, is_array($splits) ? $splits : null, (float) $data['amount']);

        $data['source'] = $source;

        $transaction = $user->transactions()->create($data);

        $transaction->tags()->attach($links);

        return $this->created($user, $transaction);
    }

    /**
     * One row, a positive amount, a 'from' and a 'to' account link; no type, no other tags. $keepAccounts
     * (recurring occurrences, like an archived type) accepts the given accounts even if archived or no
     * longer accounts since the rule was set up.
     *
     * @param array<string, mixed> $data
     */
    private function createTransfer(User $user, array $data, TransactionSource $source, bool $keepAccounts = false): Transaction
    {
        $transfer = TransferData::resolve($user, $data, $keepAccounts
            ? ['from' => is_numeric($data['from_tag_id'] ?? null) ? (int) $data['from_tag_id'] : null, 'to' => is_numeric($data['to_tag_id'] ?? null) ? (int) $data['to_tag_id'] : null]
            : []);

        $extras = TransferData::extras($user, $data, $transfer['amount']);

        $attributes = Arr::only($data, ['at', 'note', 'location', 'external_source', 'external_id', 'external_meta', 'import_batch_id']);
        $attributes['amount'] = $transfer['amount'];
        $attributes['kind'] = Transaction::KIND_TRANSFER;
        $attributes['source'] = $source;

        $transaction = $user->transactions()->create($attributes);
        $transaction->tags()->attach(TransferData::transferLinks($transfer['from'], $transfer['to'], $transfer['amount'], $extras));

        return $this->created($user, $transaction);
    }

    private function created(User $user, Transaction $transaction): Transaction
    {
        UserAnalytics::firstTransaction($user);

        // Reload from DB so the response reflects stored amount (not in-memory input).
        $transaction = $transaction->fresh()->load(['tags', 'attachments', 'transactionType']);
        TransactionsChanged::dispatch((int) $user->id, 'created', [(int) $transaction->id]);

        return $transaction;
    }
}
