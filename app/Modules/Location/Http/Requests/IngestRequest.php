<?php

declare(strict_types=1);

namespace App\Modules\Location\Http\Requests;

use App\Modules\Location\Application\LocationIngest;
use Illuminate\Foundation\Http\FormRequest;

/** Batch titik lokasi. Otorisasi dilakukan di controller lewat Authorizer. */
final class IngestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'records' => ['required', 'array', 'min:1', 'max:'.LocationIngest::MAX_BATCH],
            'records.*' => ['array'],
            'records.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'records.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'records.*.accuracy' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'records.*.speed' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'records.*.battery' => ['nullable', 'numeric', 'between:0,100'],
            'records.*.recorded_at' => ['nullable', 'date'],
        ];
    }
}
