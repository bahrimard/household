<?php

declare(strict_types=1);

namespace App\Modules\Location\Http\Requests;

use App\Modules\Location\Domain\LocationScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class GrantConsentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'subject_user_id' => ['nullable', 'uuid'],
            'viewer_user_id' => ['required', 'uuid'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(LocationScope::values())],
            'duration' => ['required', 'string', 'max:20'],
            'consent' => ['nullable', 'boolean'],
        ];
    }
}
