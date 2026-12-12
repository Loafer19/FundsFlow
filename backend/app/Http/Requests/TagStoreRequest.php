<?php

namespace App\Http\Requests;

use App\Models\Tag;
use App\Models\TransactionType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class TagStoreRequest extends FormRequest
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
        $tag = $this->route('tag');

        $parentIdRules = [
            'nullable',
            'integer',
            Rule::exists('tags', 'id')->where('user_id', $this->user()->id)->whereNull('deleted_at'),
        ];

        if ($tag instanceof Tag) {
            $parentIdRules[] = Rule::notIn([(int) $tag->id]);
        }

        // PATCH is a partial update (MCP); POST/PUT need the full record.
        $presence = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'parent_id' => $parentIdRules,
            'title' => $presence . '|string|max:255',
            'emoji' => $presence . '|string|max:255',
            // role replaces calc_balance; calc_balance is still read as an alias (true = account) for older clients.
            'role' => ['sometimes', Rule::in(Tag::ROLES)],
            'calc_balance' => 'sometimes|boolean',
            // Only an account keeps it (CreateTagAction / UpdateTagAction clear it on a category).
            'initial_balance' => 'sometimes|nullable|numeric|between:-9999999999999.99,9999999999999.99',
            // One of the user's own transaction types (an archived one only when the tag already has it).
            'default_transaction_type_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('transaction_types', 'id')->where('user_id', $this->user()->id),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $tag = $this->route('tag');
            $this->checkDefaultType($validator, $tag instanceof Tag ? $tag : null);
            $parentId = $this->input('parent_id');

            if (!$tag instanceof Tag || $parentId === null || $parentId === '') {
                return;
            }

            $parentId = (int) $parentId;
            $visited = [];
            $currentId = $parentId;

            while ($currentId !== null) {
                if ($currentId === (int) $tag->id) {
                    $validator->errors()->add('parent_id', 'A tag cannot be nested under itself or its descendants.');

                    return;
                }

                if (isset($visited[$currentId])) {
                    return;
                }

                $visited[$currentId] = true;
                $currentId = Tag::query()
                    ->where('user_id', $this->user()->id)
                    ->whereKey($currentId)
                    ->value('parent_id');
            }
        });
    }

    /** An archived type can stay on a tag that already has it, but cannot be newly picked. */
    private function checkDefaultType(Validator $validator, ?Tag $tag): void
    {
        $typeId = $this->input('default_transaction_type_id');

        if ($typeId === null || $typeId === '' || $validator->errors()->has('default_transaction_type_id')) {
            return;
        }

        if ($tag !== null && (int) $tag->default_transaction_type_id === (int) $typeId) {
            return;
        }

        $archived = TransactionType::onlyTrashed()
            ->where('user_id', $this->user()->id)
            ->whereKey((int) $typeId)
            ->exists();

        if ($archived) {
            $validator->errors()->add('default_transaction_type_id', 'This type is archived. Pick an active type.');
        }
    }
}
