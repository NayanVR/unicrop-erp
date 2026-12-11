<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a specification: this parameter, between these two numbers. */
#[Fillable([
    'lab_spec_id', 'lab_parameter_id', 'parameter_name', 'unit',
    'min_value', 'max_value', 'target_value', 'is_critical', 'sort_order',
])]
class LabSpecLimit extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_value'    => 'decimal:4',
            'max_value'    => 'decimal:4',
            'target_value' => 'decimal:4',
            'is_critical'  => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<LabSpec, LabSpecLimit>
     */
    public function spec(): BelongsTo
    {
        return $this->belongsTo(LabSpec::class, 'lab_spec_id');
    }

    /**
     * @return BelongsTo<LabParameter, LabSpecLimit>
     */
    public function parameter(): BelongsTo
    {
        return $this->belongsTo(LabParameter::class, 'lab_parameter_id');
    }

    /** "70 – 75", "min 98", "max 0.5" — the limit as a person reads it. */
    public function range(): string
    {
        $min = $this->min_value === null ? null : rtrim(rtrim((string) $this->min_value, '0'), '.');
        $max = $this->max_value === null ? null : rtrim(rtrim((string) $this->max_value, '0'), '.');

        return match (true) {
            $min !== null && $max !== null => $min.' – '.$max,
            $min !== null                  => 'min '.$min,
            $max !== null                  => 'max '.$max,
            default                        => '—',
        };
    }
}
