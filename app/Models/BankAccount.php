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
    'account_id',
    'external_id',
    'type',
    'subtype',
    'name',
    'number',
    'balance',
    'credit_limit',
    'available_credit_limit',
    'minimum_payment',
    'bill_close_date',
    'bill_due_date',
])]
class BankAccount extends Model
{
    use BelongsToHouse;

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'credit_limit' => 'decimal:2',
            'available_credit_limit' => 'decimal:2',
            'minimum_payment' => 'decimal:2',
            'bill_close_date' => 'date',
            'bill_due_date' => 'date',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(BankConnection::class, 'bank_connection_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }

    public function isCreditCard(): bool
    {
        return $this->type === 'CREDIT';
    }
}
