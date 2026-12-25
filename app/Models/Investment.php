<?php

namespace App\Models;

use App\Traits\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'house_id',
    'bank_connection_id',
    'external_id',
    'type',
    'subtype',
    'name',
    'code',
    'issuer',
    'currency_code',
    'status',
    'balance',
    'amount',
    'amount_original',
    'amount_profit',
    'amount_withdrawal',
    'taxes',
    'taxes2',
    'quantity',
    'value',
    'rate',
    'rate_type',
    'fixed_annual_rate',
    'annual_rate',
    'last_month_rate',
    'last_twelve_months_rate',
    'reference_date',
    'issue_date',
    'due_date',
    'grace_period_date',
])]
class Investment extends Model
{
    use BelongsToHouse;

    /** Vendido ou transferido por inteiro: não entra nos totais. */
    public const STATUS_TOTAL_WITHDRAWAL = 'TOTAL_WITHDRAWAL';

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'amount' => 'decimal:2',
            'amount_original' => 'decimal:2',
            'amount_profit' => 'decimal:2',
            'amount_withdrawal' => 'decimal:2',
            'taxes' => 'decimal:2',
            'taxes2' => 'decimal:2',
            'quantity' => 'float',
            'value' => 'float',
            'rate' => 'float',
            'fixed_annual_rate' => 'float',
            'annual_rate' => 'float',
            'last_month_rate' => 'float',
            'last_twelve_months_rate' => 'float',
            'reference_date' => 'date',
            'issue_date' => 'date',
            'due_date' => 'date',
            'grace_period_date' => 'date',
        ];
    }

    public function bankConnection(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(InvestmentTransaction::class);
    }
}
