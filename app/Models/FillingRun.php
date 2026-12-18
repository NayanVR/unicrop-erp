<?php

namespace App\Models;

use App\Models\Concerns\RaisesLabBatch;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['filling_recipe_id', 'our_brand', 'packing_size', 'bottle_shape', 'quantity', 'user_id', 'items', 'charges'])]
class FillingRun extends Model
{
    use RaisesLabBatch;

    protected $casts = [
        'items'    => 'array',
        'charges'  => 'array',
        'quantity' => 'float',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function fillingRecipe(): BelongsTo
    {
        return $this->belongsTo(FillingRecipe::class);
    }
}
