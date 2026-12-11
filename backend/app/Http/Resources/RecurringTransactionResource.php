<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RecurringTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount' => $this->amount,
            'note' => $this->note,
            // 'standard' or 'transfer' (amount > 0, generated as transfers from → to).
            'kind' => $this->kind ?? 'standard',
            'transfer_from_tag_id' => $this->transferSide('from'),
            'transfer_to_tag_id' => $this->transferSide('to'),
            'transaction_type_id' => $this->transaction_type_id !== null ? (int) $this->transaction_type_id : null,
            'data' => $this->data ?: (object) [],
            'frequency' => $this->frequency,
            'starts_at' => $this->starts_at,
            'next_run_at' => $this->next_run_at,
            'ends_at' => $this->ends_at,
            'active' => $this->active,
            'tags' => TagResource::collection($this->whenLoaded('tags')),
        ];
    }

    private function transferSide(string $side): ?int
    {
        return $this->kind === 'transfer' && $this->relationLoaded('tags') ? $this->resource->transferTagId($side) : null;
    }
}
