<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\GoesToTheBin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\RawMaterial;

#[Fillable(['product_id', 'name', 'category', 'packing_size', 'batch_size', 'batch_unit', 'output_raw_material_id', 'notes', 'charges', 'is_active', 'last_changes'])]
class Bom extends Model
{
    use BelongsToCompany;
    use GoesToTheBin;

    /** @inheritDoc */
    public function binSummary(): ?string
    {
        return 'Batch '.$this->batch_size.' '.$this->batch_unit;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_changes' => 'array',
            'batch_size' => 'decimal:3',
            'charges'    => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<BomItem>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BomItem::class);
    }

    /**
     * @return BelongsTo<RawMaterial, Bom>
     */
    public function outputMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'output_raw_material_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
