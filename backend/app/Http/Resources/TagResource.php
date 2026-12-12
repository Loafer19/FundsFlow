<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TagResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'title' => $this->title,
            'emoji' => $this->emoji,
            // 'category' or 'account' (an account holds money: balance row, transfer ends).
            'role' => $this->role,
            'initial_balance' => $this->initial_balance !== null ? (float) $this->initial_balance : null,
            // Legacy alias of role === 'account' for older clients.
            'calc_balance' => $this->role === 'account',
            // Type selected on a new transaction when this tag is picked first (null = none).
            'default_transaction_type_id' => $this->default_transaction_type_id !== null ? (int) $this->default_transaction_type_id : null,
            // On a transaction or recurring rule: the link's role ('from' / 'to' side of a transfer, 'fee' for a
            // transfer fee's category, null otherwise) and its positive amount (a split part, the total that left /
            // arrived, the fee; null when the whole amount applies, see TagSplits). Not the tag's own role above.
            'link_role' => $this->when($this->onLink(), fn () => $this->pivot->role),
            'link_amount' => $this->whenPivotLoaded('tag_transaction', fn () => $this->pivot->amount !== null ? (float) $this->pivot->amount : null),
            'archived_at' => $this->deleted_at?->toIso8601String(),
            // Only on the tag list (withCount); nested copies on transactions/budgets omit it.
            'transactions_count' => $this->whenCounted('transactions'),
        ];
    }

    private function onLink(): bool
    {
        return $this->hasPivotLoaded('tag_transaction') || $this->hasPivotLoaded('recurring_transaction_tag');
    }
}
