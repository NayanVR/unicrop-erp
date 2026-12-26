<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A key an outside assistant uses to act in the ERP as a particular user. */
#[Fillable(['company_id', 'user_id', 'created_by', 'name', 'token_hash', 'abilities', 'is_active'])]
class AiToken extends Model
{
    /** Everything a key can be allowed to do, and what each one means. */
    public const ABILITIES = [
        'read'           => 'Look things up — products, rates, stock, parties, orders',
        'orders.create'  => 'Create orders (always as drafts, for someone to confirm)',
        'bills.create'   => 'Record purchase bills',
        'parties.create' => 'Add customers — for a CRM that sends each new one across',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'abilities'    => 'array',
            'is_active'    => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, AiToken>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, AiToken>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Make a key. The plain text is returned once and never stored — only its
     * hash, so a leaked database does not hand anyone the key.
     *
     * @param  array<int, string>  $abilities
     * @return array{token: AiToken, plain: string}
     */
    public static function issue(int $companyId, int $userId, string $name, array $abilities, ?int $createdBy = null): array
    {
        $plain = 'ubc_'.Str::random(48);

        $token = self::create([
            'company_id' => $companyId,
            'user_id'    => $userId,
            'created_by' => $createdBy,
            'name'       => $name,
            'token_hash' => hash('sha256', $plain),
            'abilities'  => array_values(array_intersect($abilities, array_keys(self::ABILITIES))),
            'is_active'  => true,
        ]);

        return ['token' => $token, 'plain' => $plain];
    }

    /** The live key this plain text belongs to, if any. */
    public static function findByPlain(string $plain): ?self
    {
        return self::query()
            ->where('token_hash', hash('sha256', trim($plain)))
            ->where('is_active', true)
            ->first();
    }

    public function allows(string $ability): bool
    {
        return in_array($ability, $this->abilities ?? [], true);
    }

    /** The last few characters, for telling two keys apart on screen. */
    public function hint(): string
    {
        return 'ubc_…'.substr($this->token_hash, -6);
    }
}
