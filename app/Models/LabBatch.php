<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A quantity of one thing, made or received at one time.
 *
 * It starts in quarantine: on the premises and counted, but not yet cleared
 * for use. Only somebody with the authority to release may move it out of
 * there, and the decision is recorded with its reason.
 */
#[Fillable([
    'company_id', 'batch_number', 'source_type', 'source_id',
    'subject_type', 'subject_id', 'subject_name',
    'quantity', 'unit', 'manufactured_on', 'expires_on', 'vendor_name',
    'status', 'decided_by', 'decided_at', 'decision_note', 'notes', 'created_by',
])]
class LabBatch extends Model
{
    use BelongsToCompany;

    public const QUARANTINE = 'quarantine';
    public const RELEASED   = 'released';
    public const REJECTED   = 'rejected';
    public const HOLD       = 'hold';

    /** @var array<string, string> */
    public const STATUSES = [
        self::QUARANTINE => 'Quarantine',
        self::RELEASED   => 'Released',
        self::REJECTED   => 'Rejected',
        self::HOLD       => 'On hold',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity'        => 'decimal:3',
            'manufactured_on' => 'date',
            'expires_on'      => 'date',
            'decided_at'      => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, LabBatch>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, LabBatch>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<LabSample>
     */
    public function samples(): HasMany
    {
        return $this->hasMany(LabSample::class);
    }

    /**
     * @return HasMany<LabTest>
     */
    public function tests(): HasMany
    {
        return $this->hasMany(LabTest::class);
    }

    /**
     * @return BelongsTo<User, LabBatch>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isUsable(): bool
    {
        return $this->status === self::RELEASED;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** True once the batch is past its expiry, whatever its status says. */
    public function hasExpired(): bool
    {
        return $this->expires_on !== null && $this->expires_on->isPast();
    }
}
