<?php

declare(strict_types=1);

namespace App\Modules\Location\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StartShareRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'precision' => ['required', 'in:exact,approx'],
            'duration' => ['required', 'string', 'max:20'],
            'save_history' => ['nullable', 'boolean'],
        ];
    }
}
