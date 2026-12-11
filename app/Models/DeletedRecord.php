<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing somebody deleted, kept so it can be found again. */
#[Fillable(['company_id', 'deleted_by', 'model', 'record_id', 'label', 'summary', 'data', 'restored_at'])]
class DeletedRecord extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data'        => 'array',
            'restored_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, DeletedRecord>
     */
    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    /** "Material", "Bill of Materials" — the kind, as a person would say it. */
    public function kind(): string
    {
        return self::KINDS[$this->model] ?? class_basename($this->model);
    }

    /**
     * Only rows that stand on their own can be put back. Anything whose
     * children were swept up with it would come back half empty, which is
     * worse than not offering it at all.
     */
    public function isRestorable(): bool
    {
        return $this->restored_at === null && in_array($this->model, self::RESTORABLE, true);
    }

    /** @var array<class-string, string> */
    public const KINDS = [
        RawMaterial::class       => 'Material',
        Bom::class               => 'Bill of Materials',
        FillingRecipe::class     => 'Filling Recipe',
        Party::class             => 'Party',
        Product::class           => 'Product Mapping',
        CompanyAsset::class      => 'Asset',
        PriceListItem::class     => 'Price List Product',
        PurchaseBill::class      => 'Purchase Bill',
        Godown::class            => 'Godown',
        InventoryCategory::class => 'Inventory Category',
        UnitTransfer::class      => 'Unit Transfer',
        FinishedGood::class      => 'Finished Good',
        LabParameter::class      => 'Lab Parameter',
        RndTrial::class          => 'R&D Trial',
    ];

    /** @var array<int, class-string> */
    public const RESTORABLE = [
        CompanyAsset::class,
        Party::class,
        Product::class,
        PurchaseBill::class,
        Godown::class,
        InventoryCategory::class,
        FinishedGood::class,
        LabParameter::class,
    ];
}
