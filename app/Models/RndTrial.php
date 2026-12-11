<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\GoesToTheBin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One experiment.
 *
 * Kept apart from the production recipes so an experiment is never mistaken
 * for something the factory should make — but what it consumes is real stock,
 * so the cost of trying is not invisible.
 */
#[Fillable([
    'company_id', 'trial_number', 'title', 'objective', 'status', 'outcome',
    'conclusion', 'batch_size', 'batch_unit', 'started_on', 'ended_on',
    'owner_id', 'promoted_bom_id', 'promoted_at', 'stock_consumed', 'notes',
])]
class RndTrial extends Model
{
    use BelongsToCompany;
    use GoesToTheBin;

    /** @var array<string, string> */
    public const STATUSES = [
        'planned'   => 'Planned',
        'running'   => 'Running',
        'completed' => 'Completed',
        'abandoned' => 'Abandoned',
    ];

    /**
     * Whether it worked is kept apart from whether it is finished: a trial can
     * be complete and have failed, which is a result, not an error.
     *
     * @var array<string, string>
     */
    public const OUTCOMES = [
        'succeeded'    => 'Succeeded',
        'failed'       => 'Failed',
        'inconclusive' => 'Inconclusive',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'batch_size'     => 'decimal:3',
            'started_on'     => 'date',
            'ended_on'       => 'date',
            'promoted_at'    => 'datetime',
            'stock_consumed' => 'boolean',
        ];
    }

    /**
     * @return HasMany<RndTrialItem>
     */
    public function items(): HasMany
    {
        return $this->hasMany(RndTrialItem::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return HasMany<RndObservation>
     */
    public function observations(): HasMany
    {
        return $this->hasMany(RndObservation::class)->orderBy('observed_at')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, RndTrial>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<Bom, RndTrial>
     */
    public function promotedBom(): BelongsTo
    {
        return $this->belongsTo(Bom::class, 'promoted_bom_id');
    }

    /** What the materials put into it came to. */
    public function materialCost(): float
    {
        return (float) $this->items->sum(fn (RndTrialItem $item) => (float) ($item->amount ?? 0));
    }

    public function isPromoted(): bool
    {
        return $this->promoted_bom_id !== null;
    }

    public function binLabel(): string
    {
        return $this->trial_number.' · '.$this->title;
    }

    public function binSummary(): string
    {
        return trim(($this->objective ?? '').' '.($this->conclusion ?? '')) ?: $this->statusLabel();
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
