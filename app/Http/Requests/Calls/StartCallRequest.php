<?php

namespace App\Http\Requests\Calls;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StartCallRequest extends FormRequest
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
            'client_request_id' => ['required', 'uuid'],
            'lead_id' => ['nullable', 'integer', 'min:1'],
            'follow_up_id' => ['nullable', 'integer', 'min:1'],
            'phone' => ['nullable', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $targets = array_filter([
                    $this->filled('lead_id'),
                    $this->filled('follow_up_id'),
                    $this->filled('phone'),
                ]);

                if (count($targets) !== 1) {
                    $validator->errors()->add(
                        'target',
                        'Provide exactly one of lead_id, follow_up_id, or phone.'
                    );
                }
            },
        ];
    }
}
