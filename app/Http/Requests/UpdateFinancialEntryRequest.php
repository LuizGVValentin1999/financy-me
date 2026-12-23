<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateFinancialEntryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $houseId = $this->user()?->getCurrentHouse()?->id;

        return [
            'account_id' => [
                // Um previsto que vira pago precisa de conta, senão some do saldo e da projeção.
                Rule::requiredIf(fn () => $this->input('status') === 'paid'
                    && $this->route('financialEntry')?->status === 'planned'),
                'nullable',
                'integer',
                Rule::exists('accounts', 'id')->where('house_id', $houseId),
            ],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where('house_id', $houseId),
            ],
            'direction' => ['required', Rule::in(['inflow', 'outflow'])],
            'amount' => ['required', 'numeric', 'gt:0'],
            'moved_at' => ['required', 'date'],
            // paid = já aconteceu; planned = conta a pagar/receber (previsto).
            'status' => ['sometimes', Rule::in(['paid', 'planned'])],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'account_id.required' => 'Escolha a conta ao marcar um previsto como pago.',
        ];
    }
}
