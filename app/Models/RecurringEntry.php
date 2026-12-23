<?php

namespace App\Models;

use App\Traits\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Conta fixa: salário, aluguel, assinatura... Gera lançamentos previstos todo mês ou ano. */
#[Fillable([
    'house_id',
    'account_id',
    'category_id',
    'direction',
    'amount',
    'description',
    'frequency',
    'day_of_month',
    'month_of_year',
    'starts_on',
    'ends_on',
    'is_active',
    'generated_until',
])]
class RecurringEntry extends Model
{
    use BelongsToHouse;

    // Mesmos padrões do banco, para a regra recém-criada já vir ativa em memória.
    protected $attributes = [
        'is_active' => true,
        'frequency' => 'monthly',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'day_of_month' => 'integer',
            'month_of_year' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'is_active' => 'boolean',
            'generated_until' => 'date',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(FinancialEntry::class);
    }
}
