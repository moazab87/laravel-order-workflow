<?php

namespace App\Http;

final class CreateOrderRequest extends OrderOperationRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'customer' => ['required', 'string', 'max:100'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'items.*' => ['required', 'array:product_id,quantity'],
            'items.*.product_id' => ['required', 'integer:strict', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer:strict', 'between:1,1000'],
        ];
    }
}
