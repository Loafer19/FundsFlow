<?php

namespace App\Actions\Transactions;

use App\Actions\Monobank\LearnMonobankTagRuleAction;
use App\Events\TransactionsChanged;
use App\Models\Transaction;
use App\Models\User;
use App\Support\TagIds;
use App\Support\TagSplits;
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
        $splitsGiven = array_key_exists('splits', $data);
        $splits = is_array($data['splits'] ?? null) ? $data['splits'] : null;
        unset($data['transaction_type_id'], $data['data'], $data['add_options'], $data['default_tags'], $data['from_tag_id'], $data['to_tag_id'], $data['splits'], $data['fee'], $data['received_amount'], $data['fee_tag_id']);
        $data = [...$data, ...$typed];
        $data['kind'] = Transaction::KIND_STANDARD;

        // PATCH without 'tags' must keep the current tags; only an explicit key (even [] / null) syncs.
        $syncTags = array_key_exists('tags', $data);
        $tags = $syncTags
            ? TagIds::forSync($user, $data['tags'] ?? [], $transaction->tags()->pluck('tags.id'))
            : [];
        unset($data['tags']);

        // Category split (positive parts, see TagSplits). Left out, the current split stays while the tags and
        // the amount still fit it; otherwise (other tags, a smaller amount) it is dropped. A former transfer has none.
        $transaction->loadMissing('tags');
        $finalTags = $syncTags ? $tags : $transaction->tags->pluck('id')->map(fn ($id) => (int) $id)->all();
        $amount = (float) ($data['amount'] ?? $transaction->amount);

        if (!$splitsGiven) {
            $splits = $wasTransfer ? null : TagSplits::current($transaction);

            if ($splits !== null) {
                $splitIds = array_column($splits, 'tag_id');
                $fits = round(array_sum(array_column($splits, 'amount')), 2) <= round(abs($amount), 2)
                    && array_diff($splitIds, $finalTags) === [];

                try {
                    $splits = $fits ? $splits : null;
                    TagSplits::links($user, $finalTags, $splits, $amount);
                } catch (ValidationException) {
                    $splits = null;
                }
            }
        }

        $links = TagSplits::links($user, $finalTags, $splits, $amount);

        DB::transaction(function () use ($transaction, $data, $links) {
            $transaction->update($data);
            // Writes every link's role and amount: a former transfer's sides become plain tags.
            $transaction->tags()->sync($links);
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

        $extras = TransferData::extras($user, $data, $transfer['amount'], $wasTransfer ? TransferData::currentExtras($transaction) : []);

        $attributes = Arr::only($data, ['at', 'note', 'location']);
        $attributes['amount'] = $transfer['amount'];
        $attributes['kind'] = Transaction::KIND_TRANSFER;
        // A transfer has no type; the old field values stay in data, like a typeless transaction.
        $attributes['transaction_type_id'] = null;

        DB::transaction(function () use ($transaction, $attributes, $transfer, $extras) {
            $transaction->update($attributes);
            $transaction->tags()->sync(TransferData::transferLinks($transfer['from'], $transfer['to'], $transfer['amount'], $extras));
        });

        $transaction = $transaction->fresh()->load(['tags', 'attachments', 'transactionType']);
        TransactionsChanged::dispatch((int) $user->id, 'updated', [(int) $transaction->id]);

        return $transaction;
    }
}
