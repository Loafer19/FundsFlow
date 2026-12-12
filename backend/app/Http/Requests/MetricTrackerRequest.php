<?php

namespace App\Http\Requests;

use App\Models\MetricTracker;
use App\Models\Tag;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Create (POST, all fields) or change (PATCH, any of them) a metric tracker. */
class MetricTrackerRequest extends FormRequest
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
        $presence = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'title' => [$presence, 'string', 'max:100', 'regex:/\S/u'],
            'unit' => [$presence, 'string', 'max:24', 'regex:/\S/u'],
            'mode' => [$this->isMethod('PATCH') ? 'sometimes' : 'nullable', Rule::in(MetricTracker::MODES)],
            // A category tag of the user (its expenses give a meter its cost per unit).
            'tag_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('tags', 'id')->where('user_id', $this->user()->id)->where('role', Tag::ROLE_CATEGORY),
            ],
            'size' => ['sometimes', 'nullable', Rule::in(['S', 'M', 'L'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tag_id.exists' => 'Pick one of your category tags.',
            'title.regex' => 'Enter a title.',
            'unit.regex' => 'Enter a unit.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $tagId = $this->input('tag_id');
            $trackerId = $this->route('tracker');
            $tracker = $trackerId !== null ? $this->user()->metricTrackers()->find((int) $trackerId) : null;

            if ($tagId === null || $tagId === '' || $validator->errors()->has('tag_id')) {
                return;
            }

            // An archived tag may stay linked, but cannot be newly picked.
            if ($tracker instanceof MetricTracker && (int) $tracker->tag_id === (int) $tagId) {
                return;
            }

            if (Tag::onlyTrashed()->whereKey((int) $tagId)->exists()) {
                $validator->errors()->add('tag_id', 'This tag is archived. Pick an active tag.');
            }
        });
    }
}
