<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportBankTransactionsRequest extends FormRequest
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
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('bank_transactions', 'id')->where('house_id', $houseId),
            ],
            'items.*.category_id' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where('house_id', $houseId),
            ],
            'items.*.match_entry_id' => [
                'nullable',
                'integer',
                'distinct',
                Rule::exists('financial_entries', 'id')->where('house_id', $houseId),
            ],
        ];
    }
}
