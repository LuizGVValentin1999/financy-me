<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecurringEntryRequest extends FormRequest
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
            'description' => ['required', 'string', 'max:255'],
            'direction' => ['required', Rule::in(['inflow', 'outflow'])],
            'amount' => ['required', 'numeric', 'gt:0'],
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('house_id', $houseId)],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('house_id', $houseId)],
            'frequency' => ['required', Rule::in(['monthly', 'yearly'])],
            'day_of_month' => ['required', 'integer', 'between:1,31'],
            'month_of_year' => ['nullable', 'required_if:frequency,yearly', 'integer', 'between:1,12'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'month_of_year.required_if' => 'Informe o mês das contas anuais.',
            'ends_on.after_or_equal' => 'O fim precisa ser depois do início.',
        ];
    }
}
