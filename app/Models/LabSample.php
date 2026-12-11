<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What was drawn from a batch to be tested, and where it is kept. */
#[Fillable([
    'company_id', 'lab_batch_id', 'sample_code', 'purpose',
    'quantity', 'unit', 'location', 'drawn_by', 'drawn_at', 'notes',
])]
class LabSample extends Model
{
    use BelongsToCompany;

    /** @var array<string, string> */
    public const PURPOSES = [
        'routine'   => 'Routine',
        'retest'    => 'Retest',
        'stability' => 'Stability',
        'rnd'       => 'R&D',
        'complaint' => 'Complaint',
        'retention' => 'Retention',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'drawn_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LabBatch, LabSample>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(LabBatch::class, 'lab_batch_id');
    }

    /**
     * @return HasMany<LabTest>
     */
    public function tests(): HasMany
    {
        return $this->hasMany(LabTest::class);
    }

    /**
     * @return BelongsTo<User, LabSample>
     */
    public function drawnBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'drawn_by');
    }

    public function purposeLabel(): string
    {
        return self::PURPOSES[$this->purpose] ?? $this->purpose;
    }
}
