<?php

namespace App\Actions\RecurringTransactions;

use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Support\RecurringTypeData;
use App\Support\TagIds;
use App\Support\TransferData;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class CreateRecurringTransactionAction
{
    /**
     * @param array<string, mixed> $data
     */
    public function execute(User $user, array $data): RecurringTransaction
    {
        Gate::forUser($user)->authorize('create', RecurringTransaction::class);

        $data['next_run_at'] = $data['starts_at'];
        // A new rule is always active — set explicitly so the in-memory
        // model reflects it immediately (the DB column default doesn't
        // populate back into this instance until it's re-fetched).
        $data['active'] = true;

        if (TransferData::requested($data)) {
            return $this->createTransfer($user, $data);
        }
        unset($data['from_tag_id'], $data['to_tag_id']);
        $data['kind'] = Transaction::KIND_STANDARD;

        $typed = RecurringTypeData::forWrite(
            $user,
            $data,
            (string) $data['frequency'],
            $data['next_run_at'],
        );
        $data['transaction_type_id'] = $typed['transaction_type_id'];
        $data['data'] = $typed['data'];

        $explicitTags = array_key_exists('tags', $data);
        $tagIds = TagIds::forSync($user, $data['tags'] ?? []);
        $applyDefaults = (bool) ($data['default_tags'] ?? !$explicitTags);
        unset($data['tags'], $data['add_options'], $data['default_tags']);

        if ($applyDefaults && $typed['transaction_type_id']) {
            $type = $user->transactionTypes()->find($typed['transaction_type_id']);

            if ($type) {
                $tagIds = TagIds::forSync($user, array_values(array_unique([
                    ...$tagIds,
                    ...$type->defaultTagIds(),
                ])));
            }
        }

        $rule = $user->recurringTransactions()->create($data);
        $rule->tags()->sync($tagIds);

        return $rule->load(['tags', 'transactionType']);
    }

    /**
     * A recurring transfer (e.g. monthly savings): positive amount, a 'from' and a 'to' account; no type.
     *
     * @param array<string, mixed> $data
     */
    private function createTransfer(User $user, array $data): RecurringTransaction
    {
        $transfer = TransferData::resolve($user, $data);

        $attributes = Arr::only($data, ['note', 'frequency', 'starts_at', 'next_run_at', 'ends_at', 'active']);
        $attributes['amount'] = $transfer['amount'];
        $attributes['kind'] = Transaction::KIND_TRANSFER;
        $attributes['transaction_type_id'] = null;
        $attributes['data'] = null;

        $rule = $user->recurringTransactions()->create($attributes);
        $rule->tags()->sync(TransferData::links($transfer['from'], $transfer['to'], withAmount: false));

        return $rule->load(['tags', 'transactionType']);
    }
}
