<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Receiving;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CorrectGoodsReceiptRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('grn.create') && $this->user()?->can('inventory.adjust');
    }

    public function rules(): array
    {
        $quantity = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?$/D'];

        return [
            'idempotency_key' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.goods_receipt_item_id' => ['required', 'integer', 'distinct', Rule::exists('goods_receipt_items', 'id')],
            'items.*.qty_received' => $quantity, 'items.*.qty_damaged' => $quantity,
            'items.*.expected_qty_received' => $quantity, 'items.*.expected_qty_damaged' => $quantity,
            'company_id' => ['prohibited'], 'purchase_order_id' => ['prohibited'], 'status' => ['prohibited'],
        ];
    }
}
