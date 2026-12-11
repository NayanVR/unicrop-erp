<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One examination of a batch.
 *
 * Where it came from matters as much as what it says. Our own bench and an
 * outside laboratory are both findings. A supplier's certificate is a claim
 * about goods they are selling us, which is a different thing, and is kept as
 * one so the two can be set side by side.
 */
#[Fillable([
    'company_id', 'lab_batch_id', 'lab_sample_id', 'origin', 'lab_spec_id',
    'lab_name', 'reference_no', 'sent_on', 'received_on', 'cost',
    'report_file', 'report_name', 'status', 'verdict',
    'tested_by', 'completed_at', 'remarks',
])]
class LabTest extends Model
{
    use BelongsToCompany;

    public const IN_HOUSE    = 'in_house';
    public const THIRD_PARTY = 'third_party';
    public const VENDOR_COA  = 'vendor_coa';

    /** @var array<string, string> */
    public const ORIGINS = [
        self::IN_HOUSE    => 'Our lab',
        self::THIRD_PARTY => 'Outside laboratory',
        self::VENDOR_COA  => "Supplier's COA",
    ];

    public const PASS       = 'pass';
    public const FAIL       = 'fail';
    public const NOT_JUDGED = 'not_judged';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_on'      => 'date',
            'received_on'  => 'date',
            'cost'         => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LabBatch, LabTest>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(LabBatch::class, 'lab_batch_id');
    }

    /**
     * @return BelongsTo<LabSample, LabTest>
     */
    public function sample(): BelongsTo
    {
        return $this->belongsTo(LabSample::class, 'lab_sample_id');
    }

    /**
     * @return BelongsTo<LabSpec, LabTest>
     */
    public function spec(): BelongsTo
    {
        return $this->belongsTo(LabSpec::class, 'lab_spec_id');
    }

    /**
     * @return HasMany<LabTestResult>
     */
    public function results(): HasMany
    {
        return $this->hasMany(LabTestResult::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, LabTest>
     */
    public function testedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tested_by');
    }

    /** A claim by the party selling us the goods, not a finding of ours. */
    public function isVendorClaim(): bool
    {
        return $this->origin === self::VENDOR_COA;
    }

    public function originLabel(): string
    {
        return self::ORIGINS[$this->origin] ?? $this->origin;
    }

    /** Who to name on screen: the outside lab, or our own bench. */
    public function performedBy(): string
    {
        return $this->lab_name ?: ($this->origin === self::IN_HOUSE ? 'In-house' : $this->originLabel());
    }
}
