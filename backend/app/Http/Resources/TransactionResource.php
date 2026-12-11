<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'at' => $this->at,
            'amount' => (float) $this->amount,
            // 'standard' (income > 0 / expense < 0) or 'transfer' (amount > 0, from → to account tags).
            'kind' => $this->kind ?? 'standard',
            'transfer_from_tag_id' => $this->transferSide('from'),
            'transfer_to_tag_id' => $this->transferSide('to'),
            'note' => $this->note,
            'source' => $this->source,
            'transaction_type_id' => $this->transaction_type_id !== null ? (int) $this->transaction_type_id : null,
            'data' => $this->data ?: (object) [],
            'location' => $this->location ?: null,
            'tags' => TagResource::collection($this->whenLoaded('tags')),
            'attachments' => TransactionAttachmentResource::collection($this->whenLoaded('attachments')),
        ];
    }

    private function transferSide(string $side): ?int
    {
        return $this->kind === 'transfer' && $this->relationLoaded('tags') ? $this->resource->transferTagId($side) : null;
    }
}
