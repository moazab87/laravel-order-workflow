<?php

namespace App\Http;

use Illuminate\Foundation\Http\FormRequest;

class OrderOperationRequest extends FormRequest
{
    public function validationData(): array
    {
        $body = $this->isJson() ? $this->json()->all() : $this->request->all();

        return ['idempotency_key' => $this->header('Idempotency-Key')] + $body;
    }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._-]{1,128}\z/'],
        ];
    }
}
