<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One time somebody let an order through past a customer's credit limit. */
#[Fillable([
    'company_id', 'order_id', 'party_id', 'approved_by',
    'credit_limit', 'exposure_before', 'order_amount', 'reason',
])]
class CreditOverride extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credit_limit'    => 'decimal:2',
            'exposure_before' => 'decimal:2',
            'order_amount'    => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Order, CreditOverride>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Party, CreditOverride>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /**
     * @return BelongsTo<User, CreditOverride>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
