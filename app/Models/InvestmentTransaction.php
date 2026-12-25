<?php

namespace App\Models;

use App\Traits\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'house_id',
    'investment_id',
    'external_id',
    'type',
    'movement_type',
    'date',
    'amount',
    'net_amount',
    'quantity',
    'value',
    'description',
])]
class InvestmentTransaction extends Model
{
    use BelongsToHouse;

    /** Dividendos, JCP, rendimento de FII, cupons. */
    public const TYPE_INTEREST = 'INTEREST';

    public const TYPE_AMORTIZATION = 'AMORTIZATION';

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'quantity' => 'float',
            'value' => 'float',
        ];
    }

    public function investment(): BelongsTo
    {
        return $this->belongsTo(Investment::class);
    }
}
