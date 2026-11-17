<?php

declare(strict_types=1);

namespace App\Modules\Location\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SosRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['nullable', 'in:sos,check_in'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'message' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ];
    }

    /** Kunci idempotensi dari header `Idempotency-Key` (API) atau kolom formulir (web). */
    public function idempotencyKey(): ?string
    {
        $key = (string) ($this->header('Idempotency-Key') ?: $this->input('idempotency_key', ''));

        return $key === '' ? null : mb_substr($key, 0, 80);
    }
}
