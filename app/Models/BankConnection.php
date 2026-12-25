<?php

namespace App\Models;

use App\Traits\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['house_id', 'item_id', 'name', 'status', 'sync_from', 'last_synced_at', 'last_error'])]
class BankConnection extends Model
{
    use BelongsToHouse;

    protected function casts(): array
    {
        return [
            'sync_from' => 'date',
            'last_synced_at' => 'datetime',
        ];
    }

    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class);
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(BankAccount::class);
    }

    public function investments(): HasMany
    {
        return $this->hasMany(Investment::class);
    }
}
