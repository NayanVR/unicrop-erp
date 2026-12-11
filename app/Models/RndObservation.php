<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What was seen, when it was seen. */
#[Fillable(['rnd_trial_id', 'user_id', 'observed_at', 'note', 'file', 'file_name'])]
class RndObservation extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'observed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<RndTrial, RndObservation>
     */
    public function trial(): BelongsTo
    {
        return $this->belongsTo(RndTrial::class, 'rnd_trial_id');
    }

    /**
     * @return BelongsTo<User, RndObservation>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
