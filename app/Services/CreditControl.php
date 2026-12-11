<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Party;
use Illuminate\Support\Carbon;

/**
 * How much a customer may owe, and how much they already do.
 *
 * The number that matters is exposure, not the unpaid bills alone. If only
 * bills were counted, ten orders could each be confirmed inside the limit on
 * the same afternoon, because none of them has been billed yet. Exposure is
 * everything already committed:
 *
 *     confirmed and dispatched orders  −  what has been paid against them
 *
 * and the order being confirmed is added on top before the check.
 */
class CreditControl
{
    /** What a party may owe right now: the temporary limit while it lasts. */
    public static function limitFor(Party $party): ?float
    {
        $temporary = $party->temp_credit_limit;
        $until     = $party->temp_credit_expires_on;

        if ($temporary !== null && $until !== null && Carbon::parse($until)->endOfDay()->isFuture()) {
            return (float) $temporary;
        }

        return $party->credit_limit === null ? null : (float) $party->credit_limit;
    }

    /** True when nobody has set a limit, so nothing is enforced. */
    public static function isUnlimited(Party $party): bool
    {
        return self::limitFor($party) === null;
    }

    /** Everything committed and not yet paid for. */
    public static function exposureFor(Party $party): float
    {
        $committed = Order::query()
            ->withoutGlobalScopes()
            ->where('party_id', $party->id)
            ->whereIn('status', ['confirmed', 'dispatched'])
            ->sum('total_amount');

        $paid = OrderPayment::query()
            ->join('orders', 'orders.id', '=', 'order_payments.order_id')
            ->where('orders.party_id', $party->id)
            ->sum('order_payments.amount');

        return round((float) $committed - (float) $paid, 2);
    }

    /**
     * The oldest confirmed order still not paid off, in days. Null when
     * everything is settled.
     */
    public static function oldestUnpaidDays(Party $party): ?int
    {
        $oldest = Order::query()
            ->withoutGlobalScopes()
            ->where('party_id', $party->id)
            ->whereIn('status', ['confirmed', 'dispatched'])
            ->whereRaw('(select coalesce(sum(amount), 0) from order_payments where order_payments.order_id = orders.id) < orders.total_amount')
            ->orderBy('confirmed_at')
            ->value('confirmed_at');

        return $oldest ? (int) Carbon::parse($oldest)->startOfDay()->diffInDays(now()->startOfDay()) : null;
    }

    /**
     * Whether this order may be confirmed, and why not.
     *
     * @return array{
     *     allowed: bool, blocking: bool, limit: float|null, exposure: float,
     *     order_amount: float, over_by: float, available: float|null,
     *     overdue_days: int|null, reason: string|null
     * }
     */
    public static function check(Order $order): array
    {
        $party = $order->party;
        $amount = round((float) $order->total_amount, 2);

        $base = [
            'allowed'      => true,
            'blocking'     => false,
            'limit'        => null,
            'exposure'     => 0.0,
            'order_amount' => $amount,
            'over_by'      => 0.0,
            'available'    => null,
            'overdue_days' => null,
            'reason'       => null,
        ];

        // A walk-in with no party on the order has nothing to check against.
        if (! $party) {
            return $base;
        }

        $limit    = self::limitFor($party);
        $exposure = self::exposureFor($party);
        $overdue  = self::oldestUnpaidDays($party);

        $base = [...$base, 'limit' => $limit, 'exposure' => $exposure, 'overdue_days' => $overdue];

        // Nobody has set a limit for this party: leave them as they were.
        if ($limit === null) {
            return $base;
        }

        $base['available'] = round(max(0, $limit - $exposure), 2);
        $blocks = $party->credit_policy !== 'warn';

        // Owing for longer than agreed stops further credit whatever the
        // amount: a customer inside their limit but ninety days late is the
        // one worth stopping.
        if ($party->credit_days !== null && $overdue !== null && $overdue > $party->credit_days) {
            return [...$base,
                'allowed'  => ! $blocks,
                'blocking' => $blocks,
                'reason'   => sprintf(
                    '%s has an unpaid order %d days old, past the %d day term agreed with them.',
                    $party->name, $overdue, $party->credit_days,
                ),
            ];
        }

        $after = round($exposure + $amount, 2);

        if ($after > $limit) {
            return [...$base,
                'allowed'  => ! $blocks,
                'blocking' => $blocks,
                'over_by'  => round($after - $limit, 2),
                'reason'   => sprintf(
                    '%s would owe %s against a credit limit of %s. Outstanding %s, this order %s — over by %s.',
                    $party->name, self::money($after), self::money($limit),
                    self::money($exposure), self::money($amount), self::money($after - $limit),
                ),
            ];
        }

        return $base;
    }

    private static function money(float $amount): string
    {
        return '₹'.number_format($amount, 2);
    }
}
