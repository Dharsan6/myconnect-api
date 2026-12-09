<?php

namespace App\Http\Requests\Calls;

use App\Enums\Disposition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDispositionRequest extends FormRequest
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
        $isCallback = $this->input('disposition') === Disposition::CallbackRequested->value;

        return [
            'disposition' => ['required', 'string', Rule::enum(Disposition::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'callback_at' => $isCallback
                ? ['required', 'date', 'after:now']
                : ['prohibited'],
        ];
    }
}
