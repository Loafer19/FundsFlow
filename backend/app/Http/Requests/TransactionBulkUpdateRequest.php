<?php

namespace App\Http\Requests;

use App\Models\Transaction;
use App\Support\TransactionBulkRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransactionBulkUpdateRequest extends FormRequest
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
        return [
            'transactions' => 'required|array|min:1|max:' . TransactionBulkRules::MAX_ITEMS,

            'transactions.*.id' => [
                'required',
                'integer',
                Rule::exists('transactions', 'id')->where('user_id', $this->user()->id),
            ],
            // Like a single PATCH, an item may leave out `at` (and any other field) to keep it.
            'transactions.*.at' => 'sometimes|string|date',
            'transactions.*.amount' => 'sometimes|numeric|not_in:0',
            'transactions.*.transaction_type_id' => 'nullable|integer',
            'transactions.*.data' => 'nullable|array',
            'transactions.*.add_options' => 'sometimes|boolean',
            'transactions.*.note' => 'nullable|string|max:255',
            // 'transfer' moves money between two account tags (from_tag_id → to_tag_id, amount > 0); see TransferData.
            'transactions.*.kind' => ['sometimes', Rule::in(Transaction::KINDS)],
            'transactions.*.from_tag_id' => 'sometimes|nullable|integer',
            'transactions.*.to_tag_id' => 'sometimes|nullable|integer',
            // Category split: each category tag's part, positive, together at most |amount| (see TagSplits).
            'transactions.*.splits' => 'sometimes|nullable|array|max:50',
            'transactions.*.splits.*.tag_id' => 'required|integer',
            'transactions.*.splits.*.amount' => 'required|numeric',
            // Transfer extras: a fee on top of the amount sent (optional category), a different received amount.
            'transactions.*.fee' => 'sometimes|nullable|numeric',
            'transactions.*.received_amount' => 'sometimes|nullable|numeric',
            'transactions.*.fee_tag_id' => 'sometimes|nullable|integer',
            // Where it happened ({lat, lng, title?, address?}); null clears it. Same rules as a single row.
            'transactions.*.location' => 'nullable|array',
            'transactions.*.location.lat' => 'required_with:transactions.*.location|numeric|between:-90,90',
            'transactions.*.location.lng' => 'required_with:transactions.*.location|numeric|between:-180,180',
            'transactions.*.location.title' => 'nullable|string|max:120',
            'transactions.*.location.address' => 'nullable|string|max:255',
            'transactions.*.tags' => 'nullable|array',
            'transactions.*.tags.*' => [
                'integer',
                Rule::exists('tags', 'id')->where('user_id', $this->user()->id),
            ],
        ];
    }
}
