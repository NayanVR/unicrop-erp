<?php

namespace App\Models;

use App\Models\Concerns\RemembersMaterialName;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['raw_material_id', 'material_name', 'user_id', 'godown_id', 'type', 'qty', 'previous_stock', 'new_stock', 'cost_per_unit', 'reference', 'notes', 'mfg_date', 'expiry_date'])]
class InventoryTransaction extends Model
{
    use RemembersMaterialName;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'cost_per_unit' => 'decimal:2',
            'previous_stock' => 'decimal:3',
            'new_stock' => 'decimal:3',
            'mfg_date' => 'date',
            'expiry_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<RawMaterial, InventoryTransaction>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class);
    }

    /**
     * @return BelongsTo<User, InventoryTransaction>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Godown, InventoryTransaction>
     */
    public function godown(): BelongsTo
    {
        return $this->belongsTo(Godown::class);
    }
}
