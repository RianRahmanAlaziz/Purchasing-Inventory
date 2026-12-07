<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Distribution;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateDistributionTransactionNumberRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('transaction_number'))) {
            $number = trim($this->input('transaction_number'));
            $this->merge(['transaction_number' => $number === '' ? null : $number]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->can('distribution.create') ?? false;
    }

    public function rules(): array
    {
        $rules = [
            'transaction_number' => ['present', 'nullable', 'string', 'max:100'],
        ];
        foreach (array_diff(array_keys($this->all()), ['transaction_number']) as $field) {
            $rules[$field] = ['prohibited'];
        }

        return $rules;
    }

    public function attributes(): array
    {
        return ['transaction_number' => 'No. Transaksi'];
    }
}
