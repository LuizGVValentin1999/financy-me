<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBankConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $houseId = $this->user()?->getCurrentHouse()?->id;

        return [
            'item_id' => [
                'required',
                'uuid',
                Rule::unique('bank_connections')->where('house_id', $houseId),
            ],
            'sync_from' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:-1 year'],
        ];
    }

    public function messages(): array
    {
        return [
            'item_id.uuid' => 'O item ID do Pluggy é um UUID (ex.: 3fa85f64-5717-4562-b3fc-2c963f66afa6).',
            'item_id.unique' => 'Este banco já está conectado.',
            'sync_from.after_or_equal' => 'Importe no máximo 1 ano para trás.',
        ];
    }
}
