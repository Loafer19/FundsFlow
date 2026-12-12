<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/** Log one reading of a metric tracker. */
class MetricReadingRequest extends FormRequest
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
            'value' => 'required|numeric|between:-99999999999.9999,99999999999.9999',
            'recorded_at' => 'required|date_format:Y-m-d|after_or_equal:1970-01-01|before_or_equal:2100-12-31',
            'note' => 'nullable|string|max:255',
        ];
    }
}
