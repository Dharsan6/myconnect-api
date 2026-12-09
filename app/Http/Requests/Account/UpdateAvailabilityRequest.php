<?php

namespace App\Http\Requests\Account;

use App\Enums\Availability;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAvailabilityRequest extends FormRequest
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
            'availability' => [
                'required',
                'string',
                Rule::in([
                    Availability::Available->value,
                    Availability::Unavailable->value,
                ]),
            ],
        ];
    }
}
