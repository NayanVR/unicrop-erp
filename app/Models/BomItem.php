<?php

namespace App\Models;

use App\Models\Concerns\RemembersMaterialName;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['bom_id', 'raw_material_id', 'material_name', 'qty_per_batch', 'base_potency', 'unit', 'notes'])]
class BomItem extends Model
{
    use RemembersMaterialName;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'qty_per_batch' => 'decimal:3',
            'base_potency' => 'decimal:3',
        ];
    }

    /**
     * @return BelongsTo<Bom, BomItem>
     */
    public function bom(): BelongsTo
    {
        return $this->belongsTo(Bom::class);
    }

    /**
     * @return BelongsTo<RawMaterial, BomItem>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class);
    }
}
