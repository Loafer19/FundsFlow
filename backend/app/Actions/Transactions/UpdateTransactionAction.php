<?php

namespace App\Actions\Transactions;

use App\Actions\Monobank\LearnMonobankTagRuleAction;
use App\Events\TransactionsChanged;
use App\Models\Transaction;
use App\Models\User;
use App\Support\TagIds;
use App\Support\TransactionTypeData;
use App\Support\TransferData;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UpdateTransactionAction
{
    /**
     * @param array<string, mixed> $data
     */
    public function execute(User $user, Transaction $transaction, array $data, bool $requireAllFields = true): Transaction
    {
        Gate::forUser($user)->authorize('update', $transaction);

        $wasTransfer = $transaction->isTransfer();
        $kind = $data['kind'] ?? $transaction->kind;

        if ($kind === Transaction::KIND_TRANSFER) {
            return $this->updateTransfer($user, $transaction, $data, $wasTransfer);
        }

        // Transfer → income/expense: needs a signed amount; the two accounts stay on as plain tags
        // unless new tags are given.
        if ($wasTransfer && (!array_key_exists('amount', $data) || $data['amount'] === null)) {
            throw ValidationException::withMessages(['amount' => 'Amount is required! Enter it as income (+) or an expense (−).']);
        }

        // Only touched keys come back: type, values, and the amount a computed field refills.
        $typed = TransactionTypeData::forUpdate($user, $transaction, $data, $requireAllFields);
        unset($data['transaction_type_id'], $data['data'], $data['add_options'], $data['default_tags'], $data['from_tag_id'], $data['to_tag_id']);
        $data = [...$data, ...$typed];
        $data['kind'] = Transaction::KIND_STANDARD;

        // PATCH without 'tags' must keep the current tags; only an explicit key (even [] / null) syncs.
        $syncTags = array_key_exists('tags', $data);
        $tags = $syncTags
            ? TagIds::forSync($user, $data['tags'] ?? [], $transaction->tags()->pluck('tags.id'))
            : [];
        unset($data['tags']);

        DB::transaction(function () use ($transaction, $data, $syncTags, $tags, $wasTransfer) {
            $transaction->update($data);

            if ($wasTransfer) {
                // No sides any more: the links become plain tags.
                DB::table('tag_transaction')->where('transaction_id', $transaction->id)->update(['role' => null, 'amount' => null]);
            }

            if ($syncTags) {
                $transaction->tags()->sync($tags);
            }
        });

        // Reload from DB so the response reflects stored amount (not in-memory input).
        $transaction = $transaction->fresh()->load(['tags', 'attachments', 'transactionType']);

        if ($syncTags) {
            app(LearnMonobankTagRuleAction::class)->execute($user, $transaction);
        }

        TransactionsChanged::dispatch((int) $user->id, 'updated', [(int) $transaction->id]);

        return $transaction;
    }

    /**
     * Edit a transfer (or turn an income/expense into one): at, note, amount and either side may change.
     *
     * @param array<string, mixed> $data
     */
    private function updateTransfer(User $user, Transaction $transaction, array $data, bool $wasTransfer): Transaction
    {
        $transaction->loadMissing('tags');

        $transfer = TransferData::resolve($user, $data, $wasTransfer
            ? [
                'from' => $transaction->transferTagId(Transaction::LINK_FROM),
                'to' => $transaction->transferTagId(Transaction::LINK_TO),
                'amount' => (float) $transaction->amount,
            ]
            : ['amount' => abs((float) $transaction->amount)]);

        $attributes = Arr::only($data, ['at', 'note', 'location']);
        $attributes['amount'] = $transfer['amount'];
        $attributes['kind'] = Transaction::KIND_TRANSFER;
        // A transfer has no type; the old field values stay in data, like a typeless transaction.
        $attributes['transaction_type_id'] = null;

        DB::transaction(function () use ($transaction, $attributes, $transfer) {
            $transaction->update($attributes);
            $transaction->tags()->sync(TransferData::links($transfer['from'], $transfer['to']));
        });

        $transaction = $transaction->fresh()->load(['tags', 'attachments', 'transactionType']);
        TransactionsChanged::dispatch((int) $user->id, 'updated', [(int) $transaction->id]);

        return $transaction;
    }
}
