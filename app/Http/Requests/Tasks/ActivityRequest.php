<?php

namespace App\Http\Requests\Tasks;

use App\Services\ActivityMetrics;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'range' => [
                'nullable',
                'string',
                Rule::in([
                    ActivityMetrics::RANGE_TODAY,
                    ActivityMetrics::RANGE_WEEK,
                    ActivityMetrics::RANGE_MONTH,
                ]),
            ],
        ];
    }
}
