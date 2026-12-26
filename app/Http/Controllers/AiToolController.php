<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Party;
use App\Models\PurchaseBill;
use App\Models\RawMaterial;
use App\Services\CurrentCompany;
use App\Services\PartyImport;
use App\Services\SalesCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The tools an outside assistant can use — Open WebUI, or anything else that
 * speaks OpenAPI.
 *
 * Each one answers plain JSON and says what it did in words a model can pass
 * back to the person. Nothing here bypasses the ERP's own rules: the request
 * is signed in as the user the key stands for, so the company scope and that
 * user's permissions apply exactly as on the screens.
 *
 * Orders are always created as drafts. An assistant can misread a request,
 * and a draft is a proposal somebody opens and confirms rather than a
 * commitment made on its own.
 */
class AiToolController extends Controller
{
    private const LIMIT = 15;

    // ── Looking things up ────────────────────────────────────────────────

    public function products(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        $companyId = app(CurrentCompany::class)->id();

        $products = SalesCatalogue::pricedProducts()
            ->filter(fn ($m) => $query === '' || $this->matches($m->nameForCompany($companyId), $query))
            ->take(self::LIMIT)
            ->map(fn ($m) => [
                'name'     => $m->nameForCompany($companyId),
                'unit'     => $m->unit,
                'rate'     => (float) $m->selling_rate,
                'gst'      => (float) $m->gst,
                'in_stock' => (float) $m->stock_qty,
            ])->values();

        return $this->ok($products, $products->isEmpty()
            ? "No product matches \"{$query}\"."
            : "{$products->count()} product(s) found.");
    }

    public function parties(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));

        $parties = Party::query()
            ->where('is_active', true)
            ->when($request->query('type'), fn ($q, $type) => $q->whereIn('type', [$type, 'both']))
            ->orderBy('name')
            ->get(['id', 'name', 'customer_name', 'type', 'city', 'phone', 'gst_no'])
            ->filter(fn ($p) => $query === '' || $this->matches($p->name.' '.$p->customer_name, $query))
            ->take(self::LIMIT)
            ->map(fn ($p) => [
                'id'      => $p->id,
                'name'    => $p->name,
                'contact' => $p->customer_name,
                'type'    => $p->type,
                'city'    => $p->city,
                'phone'   => $p->phone,
                'gst_no'  => $p->gst_no,
            ])->values();

        return $this->ok($parties, $parties->isEmpty()
            ? "No party matches \"{$query}\"."
            : "{$parties->count()} party(ies) found.");
    }

    public function stock(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        $companyId = app(CurrentCompany::class)->id();

        $materials = RawMaterial::query()
            ->where('approval_status', 'approved')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'stock_qty', 'min_stock', 'category'])
            ->filter(fn ($m) => $query === '' || $this->matches($m->nameForCompany($companyId), $query))
            ->take(self::LIMIT)
            ->map(fn ($m) => [
                'name'      => $m->nameForCompany($companyId),
                'category'  => $m->category,
                'in_stock'  => (float) $m->stock_qty,
                'unit'      => $m->unit,
                'low'       => (float) $m->stock_qty <= (float) $m->min_stock,
            ])->values();

        return $this->ok($materials, $materials->isEmpty()
            ? "No material matches \"{$query}\"."
            : "{$materials->count()} material(s) found.");
    }

    public function order(Request $request, string $number): JsonResponse
    {
        $order = Order::query()
            ->with('items:id,order_id,our_brand,packing_size,quantity,rate,amount,status')
            ->where('order_number', $number)
            ->first();

        if (! $order) {
            return $this->fail("No order numbered {$number}.", 404);
        }

        return $this->ok([
            'order_number' => $order->order_number,
            'status'       => $order->status,
            'customer'     => $order->company_name,
            'order_date'   => $order->order_date?->toDateString(),
            'total'        => (float) $order->total_amount,
            'items'        => $order->items->map(fn ($i) => [
                'product'  => $i->our_brand,
                'packing'  => $i->packing_size,
                'quantity' => (float) $i->quantity,
                'rate'     => (float) $i->rate,
                'amount'   => (float) $i->amount,
                'status'   => $i->status,
            ])->values(),
        ], "Order {$order->order_number} is {$order->status}.");
    }

    // ── Writing things down ──────────────────────────────────────────────

    public function createOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer'            => ['required', 'string', 'max:255'],
            'party_id'            => ['nullable', 'integer', 'exists:parties,id'],
            'phone'               => ['nullable', 'string', 'max:30'],
            'destination'         => ['nullable', 'string', 'max:255'],
            'notes'               => ['nullable', 'string', 'max:1000'],
            'items'               => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product'     => ['required', 'string', 'max:255'],
            'items.*.packing'     => ['nullable', 'string', 'max:100'],
            'items.*.quantity'    => ['required', 'numeric', 'min:0.01'],
            'items.*.rate'        => ['nullable', 'numeric', 'min:0'],
            'items.*.gst_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $user = $request->user();

        $order = DB::transaction(function () use ($data, $user) {
            $order = Order::create([
                'order_number'  => $this->nextOrderNumber(),
                'party_id'      => $data['party_id'] ?? null,
                'company_name'  => $data['customer'],
                'customer_name' => $data['customer'],
                'phone'         => $data['phone'] ?? null,
                'destination'   => $data['destination'] ?? null,
                'notes'         => trim('Entered by the assistant. '.($data['notes'] ?? '')),
                'sales_user_id' => $user?->id,
                'created_by'    => $user?->id,
                // Always a draft: somebody opens it, checks it and confirms.
                'status'        => 'draft',
                'priority'      => 'normal',
            ]);

            $subtotal = 0.0;
            $gstTotal = 0.0;

            foreach ($data['items'] as $item) {
                $quantity = (float) $item['quantity'];
                $rate     = (float) ($item['rate'] ?? $this->rateFor($item['product']));
                $gst      = (float) ($item['gst_percent'] ?? 18);
                $amount   = $quantity * $rate;
                $gstAmount = $amount * $gst / 100;

                $subtotal += $amount;
                $gstTotal += $gstAmount;

                $order->items()->create([
                    'our_brand'    => $item['product'],
                    'packing_size' => $item['packing'] ?? null,
                    'quantity'     => $quantity,
                    'rate'         => $rate,
                    'amount'       => $amount,
                    'gst_percent'  => $gst,
                    'gst_amount'   => $gstAmount,
                ]);
            }

            // Without these the draft opens showing a total of zero.
            $order->update([
                'subtotal'     => $subtotal,
                'gst_total'    => $gstTotal,
                'total_amount' => $subtotal + $gstTotal,
            ]);

            return $order;
        });

        return $this->ok(
            ['order_number' => $order->order_number, 'status' => 'draft'],
            "Draft order {$order->order_number} created for {$data['customer']}. "
            .'It is waiting in All Orders for someone to check and confirm it.',
        );
    }

    public function createPurchaseBill(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vendor'         => ['required', 'string', 'max:255'],
            'bill_number'    => ['nullable', 'string', 'max:100'],
            'bill_date'      => ['required', 'date'],
            'amount'         => ['required', 'numeric', 'min:0'],
            'gst_amount'     => ['nullable', 'numeric', 'min:0'],
            'payment_status' => ['nullable', 'in:unpaid,partial,paid'],
            'category'       => ['nullable', 'string', 'max:100'],
            'notes'          => ['nullable', 'string', 'max:1000'],
        ]);

        $bill = PurchaseBill::create([
            'vendor_name'    => $data['vendor'],
            'bill_number'    => $data['bill_number'] ?? null,
            'bill_date'      => $data['bill_date'],
            'amount'         => $data['amount'],
            'gst_amount'     => $data['gst_amount'] ?? 0,
            'payment_status' => $data['payment_status'] ?? 'unpaid',
            'category'       => $data['category'] ?? null,
            'notes'          => trim('Entered by the assistant. '.($data['notes'] ?? '')),
            'user_id'        => $request->user()?->id,
        ]);

        return $this->ok(
            ['id' => $bill->id, 'vendor' => $bill->vendor_name, 'amount' => (float) $bill->amount],
            "Purchase bill recorded: {$bill->vendor_name}, ₹".number_format((float) $bill->amount, 2)
            .' ('.$bill->payment_status.').',
        );
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function matches(string $haystack, string $needle): bool
    {
        return str_contains(mb_strtolower($haystack), mb_strtolower($needle));
    }

    /** The product's selling rate, so an order without one is still priced. */
    private function rateFor(string $product): float
    {
        return (float) (RawMaterial::query()->named($product)->value('selling_rate') ?? 0);
    }

    private function nextOrderNumber(): string
    {
        $latest = Order::withTrashed()
            ->where('order_number', 'like', 'ORD-%')
            ->orderByRaw('CAST(SUBSTRING(order_number, 5) AS UNSIGNED) DESC')
            ->value('order_number');

        $next = $latest ? ((int) substr($latest, 4)) + 1 : 1;

        while (Order::withTrashed()->where('order_number', 'ORD-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT))->exists()) {
            $next++;
        }

        return 'ORD-'.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * A customer from an outside system — the CRM.
     *
     * Goes through the same door as the spreadsheet import, so a customer
     * arriving from the CRM is treated exactly like one on a list: matched by
     * name, never overwriting a detail the office has already filled in, and
     * starting on advance payment until somebody who may grant credit grants
     * it. One door means one set of rules to understand.
     *
     * Field names are taken loosely. Every CRM spells these differently, and
     * refusing a customer because the key said "mobile_no" rather than
     * "mobile" would be a poor reason to lose one.
     */
    public function upsertCustomer(Request $request, PartyImport $import): JsonResponse
    {
        $row = $this->customerRow($request->all());

        if (($row['name'] ?? '') === '') {
            return $this->fail('A customer needs a name. Send it as "name", "party_name" or "customer_name".', 422);
        }

        $result = $import->import([$row], $request->user()?->id);

        $party = Party::query()
            ->whereRaw('lower(trim(name)) = ?', [mb_strtolower(trim($row['name']))])
            ->latest('id')
            ->first();

        $added = $result['added'] > 0;

        return $this->ok([
            'id'       => $party?->id,
            'name'     => $party?->name,
            'created'  => $added,
            'filled'   => $result['filled'] > 0,
            'unchanged' => $result['unchanged'] > 0,
        ], $added
            ? "Added {$row['name']} as a customer. They pay in advance until somebody grants them credit."
            : ($result['filled'] > 0
                ? "{$row['name']} was already on file; the details that were missing have been filled in."
                : "{$row['name']} was already on file with nothing to add."));
    }

    /**
     * One CRM record as a row the importer understands.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function customerRow(array $payload): array
    {
        // Lower-cased once so the spelling of the key does not matter.
        $flat = [];

        foreach ($payload as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $flat[mb_strtolower(str_replace([' ', '-'], '_', (string) $key))] = trim((string) $value);
            }
        }

        $first = function (array $keys) use ($flat): string {
            foreach ($keys as $key) {
                if (($flat[$key] ?? '') !== '') {
                    return $flat[$key];
                }
            }

            return '';
        };

        return [
            'name'    => $first(['name', 'party_name', 'customer_name', 'company_name', 'account_name', 'full_name']),
            'contact' => $first(['contact_person', 'contact_name', 'contact', 'owner_name', 'person']),
            'phone'   => $first(['phone', 'phone_no', 'phone_number', 'landline', 'telephone']),
            'mobile'  => $first(['mobile', 'mobile_no', 'mobile_number', 'cell', 'whatsapp']),
            'email'   => $first(['email', 'email_id', 'e_mail', 'email_address']),
            'address' => $first(['address', 'billing_address', 'full_address', 'street']),
            'city'    => $first(['city', 'town', 'district']),
            'state'   => $first(['state', 'state_name', 'region']),
            'pincode' => $first(['pincode', 'pin_code', 'pin', 'postal_code', 'zip']),
            'pan'     => $first(['pan', 'pan_no', 'pan_number', 'pan_card']),
            'gstin'   => $first(['gstin', 'gst_no', 'gst_number', 'gst', 'tax_number']),
            'website' => $first(['website', 'web_site', 'url']),
            // Everything from a CRM is somebody we sell to unless it says so.
            'group'   => $first(['group', 'type', 'party_type']),
            'regtype' => $first(['reg_type', 'registration_type']),
        ];
    }

    private function ok(mixed $data, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $message], $status);
    }
}
