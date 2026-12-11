<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * What a material or product must come out at.
 *
 * Revised by raising the version rather than editing in place, so the limits a
 * batch was judged against a year ago can still be read today.
 */
#[Fillable([
    'company_id', 'subject_type', 'subject_id', 'subject_name',
    'name', 'version', 'is_active', 'notes', 'created_by',
])]
class LabSpec extends Model
{
    use BelongsToCompany;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'version'   => 'integer',
        ];
    }

    /**
     * @return MorphTo<Model, LabSpec>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<LabSpecLimit>
     */
    public function limits(): HasMany
    {
        return $this->hasMany(LabSpecLimit::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, LabSpec>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function label(): string
    {
        return ($this->name ?: $this->subject_name).' v'.$this->version;
    }
}
