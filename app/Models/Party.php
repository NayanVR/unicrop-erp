<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\GoesToTheBin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Party extends Model
{
    use BelongsToCompany;
    use GoesToTheBin;

    /** @inheritDoc */
    public function binSummary(): ?string
    {
        return trim(($this->type ?: 'party').($this->city ? ' · '.$this->city : ''));
    }

    protected $fillable = [
        'created_by',
        'name',
        'customer_name',
        'type',
        'gst_no',
        'pan_no',
        'pan_card_path',
        'phone',
        'email',
        'address',
        'city',
        'state',
        'pincode',
        'notes',
        'is_active',
        'credit_limit',
        'credit_days',
        'credit_policy',
        'temp_credit_limit',
        'temp_credit_expires_on',
        'credit_set_by',
        'credit_set_at',
        'default_transport_type',
        'default_transport_id',
        'destination',
    ];

    protected $casts = [
        'is_active'              => 'boolean',
        'credit_limit'           => 'decimal:2',
        'temp_credit_limit'      => 'decimal:2',
        'temp_credit_expires_on' => 'date',
        'credit_set_at'          => 'datetime',
    ];

    /** Fields only someone with credit.manage may set. */
    public const CREDIT_FIELDS = [
        'credit_limit',
        'credit_days',
        'credit_policy',
        'temp_credit_limit',
        'temp_credit_expires_on',
    ];

    protected $appends = ['pan_card_url'];

    public function getPanCardUrlAttribute(): ?string
    {
        return $this->pan_card_path
            ? route('parties.pan-card', ['party' => $this->getKey()])
            : null;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(PartyDocument::class);
    }

    /**
     * @return HasMany<ProductRate>
     */
    public function productRates(): HasMany
    {
        return $this->hasMany(ProductRate::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
