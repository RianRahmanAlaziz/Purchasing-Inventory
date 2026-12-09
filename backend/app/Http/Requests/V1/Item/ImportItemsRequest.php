<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Item;

use App\Domain\Item\Policies\ItemPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class ImportItemsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->filled('idempotency_key') && $this->hasHeader('Idempotency-Key')) {
            $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
        }
    }

    public function authorize(): bool
    {
        return ItemPolicy::canCreate($this->user());
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:5120', 'extensions:xlsx'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id,deleted_at,NULL'],
            'idempotency_key' => [$this->routeIs('v1.items.import.preview') ? 'sometimes' : 'required', 'uuid'],
        ];
    }
}
