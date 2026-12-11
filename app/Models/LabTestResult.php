<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One finding.
 *
 * The limits are copied in rather than looked up, so revising a specification
 * never rewrites what an old batch was judged against.
 */
#[Fillable([
    'lab_test_id', 'lab_parameter_id', 'parameter_name', 'unit',
    'value_number', 'value_text', 'min_value', 'max_value',
    'is_critical', 'verdict', 'sort_order',
])]
class LabTestResult extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value_number' => 'decimal:4',
            'min_value'    => 'decimal:4',
            'max_value'    => 'decimal:4',
            'is_critical'  => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<LabTest, LabTestResult>
     */
    public function test(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'lab_test_id');
    }

    /**
     * @return BelongsTo<LabParameter, LabTestResult>
     */
    public function parameter(): BelongsTo
    {
        return $this->belongsTo(LabParameter::class, 'lab_parameter_id');
    }

    /**
     * Where the reading sits against the limits.
     *
     * A reading with no number and no limits cannot be judged either way, and
     * says so rather than quietly passing.
     */
    public function judge(): string
    {
        if ($this->value_number === null) {
            return LabTest::NOT_JUDGED;
        }

        if ($this->min_value === null && $this->max_value === null) {
            return LabTest::NOT_JUDGED;
        }

        $value = (float) $this->value_number;

        if ($this->min_value !== null && $value < (float) $this->min_value) {
            return LabTest::FAIL;
        }

        if ($this->max_value !== null && $value > (float) $this->max_value) {
            return LabTest::FAIL;
        }

        return LabTest::PASS;
    }

    /** What to show: the number as given, or the written reading. */
    public function reading(): string
    {
        if ($this->value_number !== null) {
            return rtrim(rtrim((string) $this->value_number, '0'), '.').($this->unit ? ' '.$this->unit : '');
        }

        return (string) ($this->value_text ?? '—');
    }
}
