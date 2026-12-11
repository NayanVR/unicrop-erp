<?php

namespace App\Models;

use App\Models\Concerns\RemembersMaterialName;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One ingredient of a trial, at the rate it cost on the day. */
#[Fillable([
    'rnd_trial_id', 'raw_material_id', 'material_name',
    'quantity', 'unit', 'rate', 'amount', 'notes', 'sort_order',
])]
class RndTrialItem extends Model
{
    use RemembersMaterialName;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'rate'     => 'decimal:4',
            'amount'   => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<RndTrial, RndTrialItem>
     */
    public function trial(): BelongsTo
    {
        return $this->belongsTo(RndTrial::class, 'rnd_trial_id');
    }

    /**
     * @return BelongsTo<RawMaterial, RndTrialItem>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class);
    }
}
