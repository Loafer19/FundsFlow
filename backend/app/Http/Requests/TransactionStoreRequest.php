<?php

namespace App\Http\Requests;

use App\Models\Transaction;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransactionStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<mixed>|string|ValidationRule>
     */
    public function rules(): array
    {
        // PATCH is a partial update; POST/PUT need the full record.
        $presence = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'at' => $presence . '|string|date',
            // A type whose computed field fills the amount may leave it out (TransactionTypeData).
            'amount' => ($this->isMethod('PATCH') ? 'sometimes' : 'required_without:transaction_type_id') . '|nullable|numeric|not_in:0',
            'note' => 'nullable|string|max:255',
            // 'transfer' moves money between two account tags (from_tag_id → to_tag_id, amount > 0); see TransferData.
            'kind' => ['sometimes', Rule::in(Transaction::KINDS)],
            'from_tag_id' => 'sometimes|nullable|integer',
            'to_tag_id' => 'sometimes|nullable|integer',
            'transaction_type_id' => 'nullable|integer',
            'data' => 'nullable|array',
            // Where it happened (set from Telegram; the web drawer can only clear it).
            'location' => 'nullable|array',
            'location.lat' => 'required_with:location|numeric|between:-90,90',
            'location.lng' => 'required_with:location|numeric|between:-180,180',
            'location.title' => 'nullable|string|max:120',
            'location.address' => 'nullable|string|max:255',
            'add_options' => 'sometimes|boolean',
            'default_tags' => 'sometimes|boolean',
            // Category split: each category tag's part, positive, together at most |amount| (see TagSplits).
            'splits' => 'sometimes|nullable|array|max:50',
            'splits.*.tag_id' => 'required|integer',
            'splits.*.amount' => 'required|numeric',
            // Transfer extras: a fee on top of the amount sent (optional category), a different received amount.
            'fee' => 'sometimes|nullable|numeric',
            'received_amount' => 'sometimes|nullable|numeric',
            'fee_tag_id' => 'sometimes|nullable|integer',
            'tags' => 'nullable|array',
            'tags.*' => [
                'integer',
                Rule::exists('tags', 'id')->where('user_id', $this->user()->id),
            ],
        ];
    }
}
