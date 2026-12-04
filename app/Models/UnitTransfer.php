<?php

namespace App\Models;

use App\Models\Concerns\GoesToTheBin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UnitTransfer extends Model
{
    use GoesToTheBin;

    /** @inheritDoc */
    public function binSummary(): ?string
    {
        return trim($this->item_name.' · '.$this->from_unit.' → '.$this->to_unit);
    }

    protected $fillable = [
        'created_by',
        'order_number',
        'from_unit',
        'to_unit',
        'item_type',
        'item_name',
        'quantity',
        'unit',
        'notes',
        'received_by_user_id',
        'received_at',
        'status',
        'transferred_at',
    ];

    protected $casts = [
        'transferred_at' => 'datetime',
        'received_at'    => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }
}
