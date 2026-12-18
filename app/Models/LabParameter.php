<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\GoesToTheBin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Something the lab can measure: pH, assay, moisture, density. */
#[Fillable(['company_id', 'name', 'unit', 'method', 'updates_potency', 'notes', 'sort_order', 'is_active'])]
class LabParameter extends Model
{
    use BelongsToCompany;
    use GoesToTheBin;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active'       => 'boolean',
            'updates_potency' => 'boolean',
        ];
    }

    /** "Assay (% w/w)" — the name with its unit, as a report prints it. */
    public function label(): string
    {
        return $this->unit ? $this->name.' ('.$this->unit.')' : $this->name;
    }

    public function binLabel(): string
    {
        return $this->label();
    }
}
