<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing the assistant asked the ERP to do, and how it went. */
#[Fillable(['ai_token_id', 'company_id', 'action', 'payload', 'status', 'result'])]
class AiRequest extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    /**
     * @return BelongsTo<AiToken, AiRequest>
     */
    public function token(): BelongsTo
    {
        return $this->belongsTo(AiToken::class, 'ai_token_id');
    }
}
