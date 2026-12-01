<?php

namespace App\Http\Controllers;

use App\Models\Bom;
use App\Models\Company;
use App\Services\CurrentCompany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Models\FillingRecipe;
use App\Models\Godown;
use App\Models\GodownStock;
use App\Models\InventoryCategory;
use App\Models\InventoryPurchaseBill;
use App\Models\InventoryPurchaseBillItem;
use App\Models\InventoryReorder;
use App\Models\InventoryTransaction;
use App\Models\Party;
use App\Models\RawMaterial;
use App\Services\LowStockAlertService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class InventoryController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $user->loadMissing('roles');
        $role = $user->roles->first()?->slug;
        $fullAccessRoles = ['admin', 'factory', 'accountant'];
        $isSales = ! in_array($role, $fullAccessRoles);
        // The factory works to cost, not to price — selling rates stay out of
        // their inventory entirely rather than just being hidden in the UI.
        $hideSellingRate = self::hidesSellingRate($role);

        // Admin sees all companies' inventory; others see only current company
        $materialsQuery = $role === 'admin'
            ? RawMaterial::withoutGlobalScopes()
            : RawMaterial::query();

        $materials = $materialsQuery
            ->withCount('transactions')
            ->where('approval_status', 'approved')
            ->orderBy('name')
            ->get();

        // For admin: attach company names grouped by company_id
        $allCompaniesInventory = collect();
        if ($role === 'admin') {
            $companies = Company::orderBy('name')->get(['id', 'name']);
            $allCompaniesInventory = $companies->map(fn ($c) => [
                'id'    => $c->id,
                'name'  => $c->name,
                'items' => $materials->where('company_id', $c->id)->values(),
            ])->filter(fn ($c) => $c['items']->isNotEmpty())->values();
        }

        // makeVisible()/loadMissing() are called on this below, so it has to be an
        // Eloquent collection even when the role has nothing pending.
        $pendingMaterials = new EloquentCollection();
        if ($role === 'admin') {
            $pendingMaterials = RawMaterial::withoutGlobalScopes()
                ->where('approval_status', 'pending')
                ->with('requestedByUser:id,name')
                ->orderByDesc('id')
                ->get();
        } elseif ($role === 'accountant') {
            $pendingMaterials = RawMaterial::query()
                ->where('approval_status', 'pending')
                ->where('requested_by', $user->id)
                ->orderByDesc('id')
                ->get();
        }

        if ($isSales) {
            // Admin controls which categories the sales team can see
            $hiddenCategories = \App\Services\SalesCatalogue::hiddenCategories();

            $materials = $materials->reject(
                fn ($m) => $hiddenCategories->contains(mb_strtolower(trim((string) $m->category)))
            )->values();
        }

        if ($hideSellingRate) {
            $materials->each(fn ($m) => $m->selling_rate = null);
            $pendingMaterials->each(fn ($m) => $m->selling_rate = null);
        }

        if ($isSales) {
            $materials->each(function ($m) {
                $m->cost_per_unit = null;
                $m->supplier      = null;
                $m->notes         = null;
                $m->hsn           = null;
                $m->gst           = null;
                $m->min_stock     = 0;
                $m->reorder_level = 0;
            });
        }

        $recentTransactions = $isSales ? collect() : InventoryTransaction::query()
            ->with(['rawMaterial:id,name,unit', 'user:id,name'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $purchaseBills = $isSales ? collect() : InventoryPurchaseBill::query()
            ->with(['items', 'user:id,name'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $reorders = $isSales ? collect() : InventoryReorder::query()
            ->with(['rawMaterial:id,name', 'receivedByUser:id,name'])
            ->orderByDesc('id')
            ->get();

        $vendors = $isSales ? collect() : Party::query()
            ->where('is_active', true)
            ->whereIn('type', ['supplier', 'both'])
            ->orderBy('name')
            ->get(['id', 'name', 'gst_no']);

        $activeMaterials = $materials->where('is_active', true);

        $stats = [
            'totalMaterials' => $materials->count(),
            'lowStock' => $activeMaterials->filter(
                fn ($m) => (float) $m->stock_qty <= (float) $m->min_stock
            )->count(),
            'outOfStock' => $activeMaterials->filter(
                fn ($m) => (float) $m->stock_qty <= 0
            )->count(),
            'totalStockValue' => $isSales ? 0 : $activeMaterials->sum(
                fn ($m) => (float) $m->stock_qty * (float) $m->cost_per_unit
            ),
        ];

        // The material editor needs the per-company name rows so they can be edited.
        $materials->each->makeVisible('companyNames');
        $pendingMaterials->each->makeVisible('companyNames');
        $materials->loadMissing('company:id,name');
        $pendingMaterials->loadMissing('company:id,name');

        // Companies a material may be named for: everything for admin, own companies otherwise.
        $nameableCompanies = ($role === 'admin'
            ? Company::query()
            : $user->companies()->getQuery())
            ->orderBy('name')
            ->get(['companies.id', 'companies.name'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])
            ->values();

        $inventoryCategories = InventoryCategory::orderBy('name')->get();
        if ($isSales) {
            $inventoryCategories = $inventoryCategories->where('visible_to_sales', true)->values();
        }

        $bomOutputMap    = $isSales ? [] : Bom::whereNotNull('output_raw_material_id')
            ->where('is_active', true)
            ->get(['output_raw_material_id', 'name'])
            ->groupBy('output_raw_material_id')
            ->map(fn ($g) => $g->pluck('name')->toArray());

        $fillingOutputMap = $isSales ? [] : FillingRecipe::whereNotNull('output_raw_material_id')
            ->where('is_active', true)
            ->get(['output_raw_material_id', 'name', 'packing_size'])
            ->groupBy('output_raw_material_id')
            ->map(fn ($g) => $g->map(fn ($r) => $r->name . ($r->packing_size ? " ({$r->packing_size})" : ''))->toArray());

        $godowns = $isSales ? collect() : Godown::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->with(['stocks.rawMaterial:id,name,unit,category'])
            ->get();

        $finishGoodGroups = RawMaterial::whereRaw("LOWER(category) LIKE ? AND LOWER(category) NOT LIKE ?", ['%finish%good%', '%semi%'])
            ->whereNotNull('group_name')
            ->where('group_name', '!=', '')
            ->selectRaw('group_name, COUNT(*) as cnt')
            ->groupBy('group_name')
            ->orderBy('group_name')
            ->get()
            ->map(fn ($r) => ['name' => $r->group_name, 'count' => (int) $r->cnt]);

        // Get nearest upcoming expiry dates per material
        $expiryMap = $isSales ? [] : \App\Models\InventoryTransaction::whereNotNull('expiry_date')
            ->where('expiry_date', '>=', now()->toDateString())
            ->orderBy('expiry_date')
            ->get(['raw_material_id', 'expiry_date'])
            ->groupBy('raw_material_id')
            ->map(fn ($group) => $group->first()->expiry_date->format('Y-m-d'));

        return Inertia::render('erp/inventory/index', array_merge(
            compact('materials', 'pendingMaterials', 'recentTransactions', 'purchaseBills', 'reorders', 'stats', 'vendors', 'inventoryCategories', 'bomOutputMap', 'fillingOutputMap', 'godowns', 'finishGoodGroups', 'expiryMap', 'allCompaniesInventory', 'nameableCompanies'),
            [
                'pageTitle' => 'Inventory',
                'canSeeSellingRate' => ! $hideSellingRate,
                'canStockIn' => self::canStockIn($user),
                'canStockOut' => self::canStockOut($user),
            ]
        ));
    }

    public function storeMaterial(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name'          => ['required','string','max:255'],
            'company_id'    => ['nullable','integer', Rule::in($this->nameableCompanyIds($request))],
            'company_names'              => ['array'],
            'company_names.*.company_id' => ['required','integer', Rule::in($this->nameableCompanyIds($request))],
            'company_names.*.name'       => ['required','string','max:255'],
            'description'   => 'nullable|string|max:2000',
            'sku'           => ['nullable','string','max:100', Rule::unique('raw_materials','sku')->where('company_id', app(CurrentCompany::class)->id())],
            'hsn'           => 'nullable|string|max:50',
            'gst'           => 'nullable|numeric|min:0|max:100',
            'unit'          => 'required|string|max:20',
            'density'       => 'nullable|numeric|min:0.0001|max:100',
            'potency'       => 'nullable|numeric|min:0.001|max:100',
            'category'      => 'nullable|string|max:100',
            'group_name'    => 'nullable|string|max:100',
            'shape'         => 'nullable|string|max:50',
            'min_stock'     => 'nullable|numeric|min:0',
            'reorder_level' => 'nullable|numeric|min:0',
            'cost_per_unit' => 'nullable|numeric|min:0',
            'selling_rate'  => 'nullable|numeric|min:0',
            'stock_qty'     => 'nullable|numeric|min:0',
            'dim_l'         => 'nullable|numeric|min:0',
            'dim_w'         => 'nullable|numeric|min:0',
            'dim_h'         => 'nullable|numeric|min:0',
            'supplier'      => 'nullable|string|max:255',
            'notes'         => 'nullable|string|max:500',
        ]);

        foreach (['cost_per_unit', 'selling_rate', 'min_stock', 'reorder_level', 'stock_qty', 'gst', 'dim_l', 'dim_w', 'dim_h'] as $field) {
            $data[$field] = $data[$field] ?? 0;
        }

        $data = $this->stripSellingRate($request, $data);

        $user = $request->user();
        $user->loadMissing('roles');
        $needsApproval = $user->roles->first()?->slug === 'accountant';

        if ($needsApproval) {
            $data['approval_status'] = 'pending';
            $data['requested_by'] = $user->id;
            $data['is_active'] = false;
        }

        $ownerCompanyId = (int) ($data['company_id'] ?? app(CurrentCompany::class)->id());
        $companyNames   = $this->resolveCompanyNames($ownerCompanyId, $data['name'], $data['company_names'] ?? []);
        $this->assertCompanyNamesAreFree($companyNames);

        unset($data['company_names'], $data['company_id']);

        $manageable = $this->nameableCompanyIds($request);

        DB::transaction(function () use ($data, $ownerCompanyId, $companyNames, $manageable) {
            $material = RawMaterial::make($data);
            $material->company_id = $ownerCompanyId;
            $material->save();

            $this->syncCompanyNames($material, $companyNames, $manageable);
        });

        $this->ensureSupplierParty($data['supplier'] ?? null);

        return redirect()->back()->with('success', $needsApproval
            ? 'Material submitted for admin approval. It will appear in inventory once approved.'
            : 'Material added.');
    }

    /**
     * Companies the current user may name a material for: every company for an
     * admin, otherwise the ones they belong to.
     *
     * @return array<int, int>
     */
    /** May this user bring stock in (purchase / return)? */
    public static function canStockIn(?\App\Models\User $user): bool
    {
        return self::hasStockRight($user, 'stock_in');
    }

    /** May this user take stock out (issue)? */
    public static function canStockOut(?\App\Models\User $user): bool
    {
        return self::hasStockRight($user, 'stock_out');
    }

    /**
     * Admins run the system, so they keep both. Everyone else needs the
     * permission, and only factory users may be given it — stock never moves
     * on the sales side whatever is ticked.
     */
    private static function hasStockRight(?\App\Models\User $user, string $permission): bool
    {
        if (! $user) {
            return false;
        }

        $user->loadMissing('roles');
        $role = $user->roles->first()?->slug;

        if ($role === 'admin') {
            return true;
        }

        if ($role !== 'factory') {
            return false;
        }

        return in_array($permission, $user->permissions ?? [], true);
    }

    /**
     * Which way a transaction moves stock. An adjustment sets the level
     * outright, so its direction depends on where that lands; null means the
     * level does not move at all.
     */
    private static function stockDirection(string $type, float $qty, float $current): ?string
    {
        return match ($type) {
            'purchase', 'return' => 'in',
            'issue'              => 'out',
            'adjustment'         => match (true) {
                abs($qty) > $current => 'in',
                abs($qty) < $current => 'out',
                default              => null,
            },
            default => null,
        };
    }

    /** Roles that must never see or write a selling rate. */
    private static function hidesSellingRate(?string $role): bool
    {
        return $role === 'factory';
    }

    /**
     * The factory never receives a selling rate, so their form posts a blank
     * one — drop it so saving a material can't wipe the stored price.
     */
    private function stripSellingRate(Request $request, array $data): array
    {
        $request->user()?->loadMissing('roles');

        if (self::hidesSellingRate($request->user()?->roles->first()?->slug)) {
            unset($data['selling_rate']);
        }

        return $data;
    }

    private function nameableCompanyIds(Request $request): array
    {
        $user = $request->user();
        $user->loadMissing('roles', 'companies');

        if ($user->roles->first()?->slug === 'admin') {
            return Company::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return $user->companies->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Fold the owning company's main name and the extra names into one ordered
     * list of company/name pairs. A company may appear more than once — the
     * same material is often sold under several names in one company — but the
     * owning company's main name always comes first, and a name repeated
     * within a company is kept only once.
     *
     * @param  array<int, array{company_id: int|string, name: string}>  $extra
     * @return array<int, array{company_id: int, name: string}>
     */
    private function resolveCompanyNames(int $ownerCompanyId, string $ownerName, array $extra): array
    {
        $pairs = [[ 'company_id' => $ownerCompanyId, 'name' => trim($ownerName) ]];

        foreach ($extra as $entry) {
            $name = trim((string) ($entry['name'] ?? ''));

            if ($name !== '') {
                $pairs[] = ['company_id' => (int) $entry['company_id'], 'name' => $name];
            }
        }

        $seen = [];

        return array_values(array_filter($pairs, function (array $pair) use (&$seen) {
            $key = $pair['company_id'].'|'.mb_strtolower($pair['name']);

            if (isset($seen[$key]) || $pair['name'] === '') {
                return false;
            }

            $seen[$key] = true;

            return true;
        }));
    }

    /**
     * A name has to be unique inside a company, whether it is that company's
     * own name for a material or the default name of a material it owns.
     *
     * @param  array<int, array{company_id: int, name: string}>  $companyNames
     */
    private function assertCompanyNamesAreFree(array $companyNames, ?int $ignoreMaterialId = null): void
    {
        $errors = [];

        foreach ($companyNames as ['company_id' => $companyId, 'name' => $name]) {
            $needle = mb_strtolower($name);

            $taken = RawMaterial::withoutGlobalScopes()
                ->when($ignoreMaterialId, fn ($q) => $q->whereKeyNot($ignoreMaterialId))
                ->where(function ($q) use ($companyId, $needle) {
                    $q->whereHas(
                        'companyNames',
                        fn ($n) => $n->where('company_id', $companyId)->whereRaw('LOWER(TRIM(name)) = ?', [$needle])
                    )->orWhere(
                        fn ($own) => $own->where('company_id', $companyId)
                            ->whereRaw('LOWER(TRIM(name)) = ?', [$needle])
                            ->whereDoesntHave('companyNames', fn ($n) => $n->where('company_id', $companyId))
                    );
                })
                ->first();

            if ($taken) {
                $company = Company::find($companyId);
                $errors['company_names'][] = "\"{$name}\" is already used in " . ($company?->name ?? 'that company') . '.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Replace the material's per-company names with exactly the given list.
     * Each company's names keep the order they were given, so its first one
     * stays the name shown wherever only one will fit.
     *
     * @param  array<int, array{company_id: int, name: string}>  $companyNames
     */
    private function syncCompanyNames(RawMaterial $material, array $companyNames, array $manageableCompanyIds): void
    {
        $keep = [];
        $next = [];

        foreach ($companyNames as ['company_id' => $companyId, 'name' => $name]) {
            $position = $next[$companyId] ?? 0;
            $next[$companyId] = $position + 1;

            $keep[] = $material->companyNames()
                ->updateOrCreate(
                    ['company_id' => $companyId, 'name' => $name],
                    ['position' => $position],
                )
                ->id;
        }

        // Names belonging to companies this user cannot manage are left alone —
        // the editor never showed them, so it must not drop them either.
        $material->companyNames()
            ->whereKeyNot($keep)
            ->whereIn('company_id', [...$manageableCompanyIds, $material->company_id])
            ->delete();

        $material->load('companyNames');
    }

    public function approveMaterial(RawMaterial $material): RedirectResponse
    {
        $material->update(['approval_status' => 'approved', 'is_active' => true]);

        return redirect()->back()->with('success', "\"{$material->name}\" approved and added to inventory.");
    }

    public function rejectMaterial(RawMaterial $material): RedirectResponse
    {
        $name = $material->name;
        $material->delete();

        return redirect()->back()->with('success', "\"{$name}\" request rejected and removed.");
    }

    /**
     * Make sure a supplier typed into any inventory form (material, packaging
     * wizard, purchase bill) also exists as a Party in the Supplier/Vendor list,
     * so suppliers stay in sync no matter where they were entered.
     */
    private function ensureSupplierParty(?string $name): void
    {
        $name = trim((string) $name);
        if ($name === '') {
            return;
        }

        $existing = Party::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        if ($existing) {
            // A customer that also supplies us becomes "both".
            if ($existing->type === 'customer') {
                $existing->update(['type' => 'both']);
            }
            return;
        }

        Party::create([
            'name'      => $name,
            'type'      => 'supplier',
            'is_active' => true,
            'created_by' => auth()->id(),
        ]);
    }

    public function updateMaterial(Request $request, RawMaterial $material): RedirectResponse
    {
        $data = $request->validate([
            'name'          => ['required','string','max:255'],
            'company_id'    => ['nullable','integer', Rule::in([...$this->nameableCompanyIds($request), $material->company_id])],
            'company_names'              => ['array'],
            'company_names.*.company_id' => ['required','integer', Rule::in([...$this->nameableCompanyIds($request), $material->company_id])],
            'company_names.*.name'       => ['required','string','max:255'],
            'description'   => 'nullable|string|max:2000',
            'sku'           => ['nullable','string','max:100', Rule::unique('raw_materials','sku')->where('company_id', app(CurrentCompany::class)->id())->ignore($material->id)],
            'hsn'           => 'nullable|string|max:50',
            'gst'           => 'nullable|numeric|min:0|max:100',
            'unit'          => 'required|string|max:20',
            'density'       => 'nullable|numeric|min:0.0001|max:100',
            'potency'       => 'nullable|numeric|min:0.001|max:100',
            'category'      => 'nullable|string|max:100',
            'group_name'    => 'nullable|string|max:100',
            'shape'         => 'nullable|string|max:50',
            'min_stock'     => 'nullable|numeric|min:0',
            'reorder_level' => 'nullable|numeric|min:0',
            'cost_per_unit' => 'nullable|numeric|min:0',
            'selling_rate'  => 'nullable|numeric|min:0',
            'dim_l'         => 'nullable|numeric|min:0',
            'dim_w'         => 'nullable|numeric|min:0',
            'dim_h'         => 'nullable|numeric|min:0',
            'supplier'      => 'nullable|string|max:255',
            'notes'         => 'nullable|string|max:500',
            'is_active'     => 'boolean',
        ]);

        foreach (['cost_per_unit', 'selling_rate', 'min_stock', 'reorder_level', 'gst', 'dim_l', 'dim_w', 'dim_h'] as $field) {
            $data[$field] = $data[$field] ?? 0;
        }

        $data = $this->stripSellingRate($request, $data);

        $originalName   = $material->name;
        $ownerCompanyId = (int) ($data['company_id'] ?? $material->company_id ?? app(CurrentCompany::class)->id());

        // A client that never sends company_names (an old cached tab, a script)
        // means "leave them alone", not "clear them" — only an explicit empty
        // list from the editor removes a material's other names.
        $extraNames   = $request->has('company_names')
            ? ($data['company_names'] ?? [])
            : $material->companyNames
                // The owner's main name is supplied separately as `name`; its
                // other names here are alternatives and must survive.
                ->reject(fn ($n) => (int) $n->company_id === $ownerCompanyId && (int) $n->position === 0)
                ->map(fn ($n) => ['company_id' => $n->company_id, 'name' => $n->name])
                ->values()
                ->all();

        $companyNames = $this->resolveCompanyNames($ownerCompanyId, $data['name'], $extraNames);
        $this->assertCompanyNamesAreFree($companyNames, $material->id);

        unset($data['company_names'], $data['company_id']);

        $manageable = $this->nameableCompanyIds($request);

        DB::transaction(function () use ($material, $data, $ownerCompanyId, $companyNames, $manageable) {
            $material->fill($data);
            $material->company_id = $ownerCompanyId;
            $material->save();

            $this->syncCompanyNames($material, $companyNames, $manageable);
        });

        $this->ensureSupplierParty($data['supplier'] ?? null);

        // Keep BOM / Filling recipe names in sync when their output product is renamed.
        if (isset($data['name']) && $data['name'] !== $originalName) {
            Bom::where('output_raw_material_id', $material->id)->update(['name' => $data['name']]);
            FillingRecipe::where('output_raw_material_id', $material->id)->update(['name' => $data['name']]);
        }

        return redirect()->back()->with('success', 'Material updated.');
    }

    /** Apply a single HSN code and/or GST rate to many materials at once. */
    public function bulkTax(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids'   => 'required|array|min:1',
            'ids.*' => 'integer|exists:raw_materials,id',
            'hsn'   => 'nullable|string|max:50',
            'gst'   => 'nullable|numeric|min:0|max:100',
        ]);

        $update = [];
        if (isset($data['hsn']) && trim((string) $data['hsn']) !== '') {
            $update['hsn'] = trim((string) $data['hsn']);
        }
        if (isset($data['gst']) && $data['gst'] !== '') {
            $update['gst'] = $data['gst'];
        }

        if (empty($update)) {
            return redirect()->back()->with('error', 'Enter an HSN code or GST % to apply.');
        }

        $count = RawMaterial::whereIn('id', $data['ids'])->update($update);

        return redirect()->back()->with('success', "HSN/GST applied to {$count} product(s).");
    }

    public function destroyMaterial(RawMaterial $material): RedirectResponse
    {
        $material->delete();

        return redirect()->back()->with('success', 'Material deleted.');
    }

    public function addTransaction(Request $request, RawMaterial $material): RedirectResponse
    {
        $data = $request->validate([
            'type'          => 'required|in:purchase,issue,adjustment,return',
            'qty'           => 'required|numeric',
            'godown_id'     => 'nullable|exists:godowns,id',
            'cost_per_unit' => 'nullable|numeric|min:0',
            'reference'     => 'nullable|string|max:255',
            'notes'         => 'nullable|string|max:500',
            'mfg_date'      => 'nullable|date',
            'expiry_date'   => 'nullable|date',
        ]);

        $user      = $request->user();
        $direction = self::stockDirection($data['type'], (float) $data['qty'], (float) $material->stock_qty);

        abort_unless(match ($direction) {
            'in'  => self::canStockIn($user),
            'out' => self::canStockOut($user),
            // A no-op adjustment needs no particular side, just some right to be here.
            default => self::canStockIn($user) || self::canStockOut($user),
        }, 403);

        return DB::transaction(function () use ($data, $material, $request) {
            // The level is read, adjusted and written back, so the row has to
            // be held for the whole transaction: without this, two people
            // issuing stock at the same time both read the old level and one
            // of the two movements is lost.
            $material = RawMaterial::withoutGlobalScopes()
                ->whereKey($material->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $previous = (float) $material->stock_qty;
            $qty = $data['qty'];

            $new = match ($data['type']) {
                'purchase', 'return' => $previous + abs((float) $qty),
                'issue'              => max(0, $previous - abs((float) $qty)),
                'adjustment'         => abs((float) $qty),
                default              => $previous,
            };

            InventoryTransaction::create([
                'raw_material_id' => $material->id,
                'user_id'         => $request->user()?->id,
                'godown_id'       => $data['godown_id'] ?? null,
                'type'            => $data['type'],
                'qty'             => $data['qty'],
                'previous_stock'  => $previous,
                'new_stock'       => $new,
                'cost_per_unit'   => $data['cost_per_unit'] ?? null,
                'reference'       => $data['reference'] ?? null,
                'notes'           => $data['notes'] ?? null,
                'mfg_date'        => $data['mfg_date'] ?? null,
                'expiry_date'     => $data['expiry_date'] ?? null,
            ]);

            $material->update(['stock_qty' => $new]);

            if (! empty($data['cost_per_unit'])) {
                $material->update(['cost_per_unit' => $data['cost_per_unit']]);
            }

            $material->refresh();
            (new LowStockAlertService())->checkAndAlert($material);

            // Update godown stock if a godown is specified
            if (! empty($data['godown_id'])) {
                $this->updateGodownStock((int) $data['godown_id'], $material->id, $data['type'], abs((float) $qty));
            }

            return redirect()->back()->with('success', 'Stock updated.');
        });
    }

    private function updateGodownStock(int $godownId, int $materialId, string $type, float $qty): void
    {
        $stock = GodownStock::firstOrCreate(
            ['godown_id' => $godownId, 'raw_material_id' => $materialId],
            ['stock_qty' => 0]
        );

        $current = (float) $stock->stock_qty;

        $stock->stock_qty = match ($type) {
            'purchase', 'return' => $current + $qty,
            'issue'              => max(0, $current - $qty),
            'adjustment'         => $qty,
            default              => $current,
        };

        $stock->save();
    }

    public function storePurchaseBill(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'vendor_name'           => 'nullable|string|max:255',
            'party_id'              => 'nullable|exists:parties,id',
            'bill_number'           => 'nullable|string|max:100',
            'bill_date'             => 'nullable|date',
            'total_amount'          => 'nullable|numeric|min:0',
            'freight_charges'       => 'nullable|numeric|min:0',
            'round_off'             => 'nullable|numeric',
            'bill_file'             => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:10240',
            'add_to_stock'          => 'boolean',
            'godown_id'             => 'nullable|exists:godowns,id',
            'items'                    => 'required|array|min:1',
            'items.*.raw_material_id'  => 'nullable|exists:raw_materials,id',
            'items.*.material_name'    => 'required|string|max:255',
            'items.*.sku'              => 'nullable|string|max:100',
            'items.*.category'         => 'nullable|string|max:100',
            'items.*.hsn'              => 'nullable|string|max:50',
            'items.*.qty'              => 'required|numeric|min:0.001',
            'items.*.unit'             => 'required|string|max:20',
            'items.*.rate'             => 'nullable|numeric|min:0',
            'items.*.gst'              => 'nullable|numeric|min:0|max:100',
            'items.*.amount'           => 'nullable|numeric|min:0',
            'items.*.mfg_date'         => 'nullable|date',
            'items.*.expiry_date'      => 'nullable|date',
        ]);

        if (empty($data['vendor_name']) && empty($data['party_id'])) {
            return redirect()->back()->withErrors(['vendor_name' => 'Vendor/Supplier is required.']);
        }

        // Resolve vendor name from party if not supplied directly
        $vendorName = $data['vendor_name'] ?? null;
        if (! $vendorName && ! empty($data['party_id'])) {
            $party = Party::find($data['party_id']);
            $vendorName = $party?->name ?? '';
        }

        $billNumber = $data['bill_number'] ?? null;

        if ($billNumber && InventoryPurchaseBill::where('bill_number', $billNumber)->exists()) {
            return redirect()->back()->withErrors(['bill_number' => 'This bill number already exists.']);
        }

        $billFilePath = null;
        $billFileName = null;

        if ($request->hasFile('bill_file')) {
            $billFilePath = $request->file('bill_file')->store('inventory/bills', 'public');
            $billFileName = $request->file('bill_file')->getClientOriginalName();
        }

        // A manually-typed vendor (no party selected) should also land in the
        // Supplier/Vendor list so it can be picked next time.
        if (empty($data['party_id'])) {
            $this->ensureSupplierParty($vendorName);
        }

        DB::transaction(function () use ($data, $billNumber, $billFilePath, $billFileName, $request, $vendorName) {
            $bill = InventoryPurchaseBill::create([
                'vendor_name'     => $vendorName,
                'party_id'        => $data['party_id'] ?? null,
                'bill_number'     => $billNumber,
                'bill_date'       => $data['bill_date'] ?? null,
                'total_amount'    => $data['total_amount'] ?? 0,
                'freight_charges' => $data['freight_charges'] ?? 0,
                'round_off'       => $data['round_off'] ?? 0,
                'bill_file'       => $billFilePath,
                'bill_name'       => $billFileName,
                'add_to_stock'    => $data['add_to_stock'] ?? false,
                'user_id'         => $request->user()?->id,
            ]);

            $addToStock = (bool) ($data['add_to_stock'] ?? false);

            foreach ($data['items'] as $item) {
                $sku = $item['sku'] ?? null;

                if (! empty($item['raw_material_id'])) {
                    $material = RawMaterial::findOrFail($item['raw_material_id']);
                } elseif ($sku) {
                    $material = RawMaterial::firstOrCreate(
                        ['sku' => $sku],
                        [
                            'name'     => $item['material_name'],
                            'unit'     => $item['unit'],
                            'category' => $item['category'] ?? null,
                        ]
                    );
                } else {
                    $material = RawMaterial::firstOrCreate(
                        ['name' => $item['material_name']],
                        [
                            'unit'     => $item['unit'],
                            'category' => $item['category'] ?? null,
                        ]
                    );
                }

                InventoryPurchaseBillItem::create([
                    'inventory_purchase_bill_id' => $bill->id,
                    'raw_material_id'            => $material->id,
                    'material_name'              => $item['material_name'],
                    'sku'                        => $sku,
                    'category'                   => $item['category'] ?? null,
                    'hsn'                        => $item['hsn'] ?? null,
                    'qty'                        => $item['qty'],
                    'unit'                       => $item['unit'],
                    'rate'                       => $item['rate'] ?? 0,
                    'gst'                        => $item['gst'] ?? 0,
                    'amount'                     => $item['amount'] ?? 0,
                    'mfg_date'                   => $item['mfg_date'] ?? null,
                    'expiry_date'                => $item['expiry_date'] ?? null,
                ]);

                if ($addToStock && (float) $item['qty'] > 0) {
                    $previous = (float) $material->stock_qty;
                    $new = $previous + (float) $item['qty'];

                    $material->stock_qty = $new;
                    if (! empty($item['rate']) && (float) $item['rate'] > 0) {
                        $material->cost_per_unit = $item['rate'];
                    }
                    $material->save();

                    InventoryTransaction::create([
                        'raw_material_id' => $material->id,
                        'user_id'         => $request->user()?->id,
                        'godown_id'       => $data['godown_id'] ?? null,
                        'type'            => 'purchase',
                        'qty'             => $item['qty'],
                        'previous_stock'  => $previous,
                        'new_stock'       => $new,
                        'reference'       => $billNumber,
                        'mfg_date'        => $item['mfg_date'] ?? null,
                        'expiry_date'     => $item['expiry_date'] ?? null,
                    ]);

                    if (! empty($data['godown_id'])) {
                        $this->updateGodownStock((int) $data['godown_id'], $material->id, 'purchase', (float) $item['qty']);
                    }
                }
            }
        });

        return redirect()->back()->with('success', 'Purchase bill added.');
    }

    public function destroyPurchaseBill(InventoryPurchaseBill $bill): RedirectResponse
    {
        if ($bill->bill_file) {
            Storage::disk('public')->delete($bill->bill_file);
        }

        $bill->delete();

        return redirect()->back()->with('success', 'Bill deleted.');
    }

    public function storeReorder(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'raw_material_id'   => 'required|exists:raw_materials,id',
            'qty_ordered'       => 'required|numeric|min:0.001',
            'unit'              => 'required|string|max:20',
            'supplier'          => 'nullable|string|max:255',
            'order_date'        => 'required|date',
            'expected_delivery' => 'nullable|date',
            'transport_name'    => 'nullable|string|max:255',
            'lr_number'         => 'nullable|string|max:100',
            'notes'             => 'nullable|string|max:500',
        ]);

        InventoryReorder::create($data);
        $this->ensureSupplierParty($data['supplier'] ?? null);

        return redirect()->back()->with('success', 'Reorder created.');
    }

    public function receiveReorder(Request $request, InventoryReorder $reorder): RedirectResponse
    {
        if ($reorder->status === 'received') {
            return redirect()->back()->with('error', 'Already received.');
        }

        // Mark as received only. Stock is updated when the purchase bill is entered.
        $reorder->update([
            'status'      => 'received',
            'received_at' => now(),
            'received_by' => auth()->id(),
        ]);

        return redirect()->back()->with('success', 'Marked as received. Now enter the purchase bill to update stock.');
    }

    public function receiveWithBill(Request $request, InventoryReorder $reorder): RedirectResponse
    {
        if ($reorder->billed_at) {
            return redirect()->back()->with('error', 'Bill already entered for this order.');
        }

        $data = $request->validate([
            'vendor_name'  => 'required|string|max:255',
            'bill_number'  => 'nullable|string|max:100',
            'bill_date'    => 'nullable|date',
            'rate'         => 'nullable|numeric|min:0',
            'total_amount' => 'nullable|numeric|min:0',
            'bill_file'    => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:10240',
        ]);

        // Duplicate bill number check
        if (! empty($data['bill_number'])) {
            $exists = InventoryPurchaseBill::where('bill_number', $data['bill_number'])->exists();
            if ($exists) {
                return redirect()->back()->withErrors(['bill_number' => 'This bill number already exists.']);
            }
        }

        $billFile = null;
        $billName = null;
        if ($request->hasFile('bill_file')) {
            $billFile = $request->file('bill_file')->store('inventory/bills', 'public');
            $billName = $request->file('bill_file')->getClientOriginalName();
        }

        DB::transaction(function () use ($data, $reorder, $billFile, $billName, $request) {
            $material = RawMaterial::findOrFail($reorder->raw_material_id);
            $qty      = (float) $reorder->qty_ordered;
            $rate     = (float) ($data['rate'] ?? 0);
            $amount   = $rate > 0 ? round($qty * $rate, 2) : (float) ($data['total_amount'] ?? 0);

            // Create purchase bill
            $bill = InventoryPurchaseBill::create([
                'vendor_name'  => $data['vendor_name'],
                'bill_number'  => $data['bill_number'] ?? null,
                'bill_date'    => $data['bill_date'] ?? null,
                'total_amount' => $amount,
                'bill_file'    => $billFile,
                'bill_name'    => $billName,
                'add_to_stock' => true,
                'user_id'      => auth()->id(),
            ]);

            // Create purchase bill item
            InventoryPurchaseBillItem::create([
                'inventory_purchase_bill_id' => $bill->id,
                'raw_material_id'            => $material->id,
                'material_name'              => $material->name,
                'sku'                        => $material->sku,
                'category'                   => $material->category,
                'hsn'                        => $material->hsn,
                'qty'                        => $qty,
                'unit'                       => $reorder->unit,
                'rate'                       => $rate,
                'gst'                        => (float) ($material->gst ?? 0),
                'amount'                     => $amount,
            ]);

            // Update stock
            $previous = (float) $material->stock_qty;
            $new      = $previous + $qty;
            $material->stock_qty = $new;
            if ($rate > 0) {
                $material->cost_per_unit = $rate;
            }
            $material->save();

            // Transaction log
            InventoryTransaction::create([
                'raw_material_id' => $material->id,
                'user_id'         => auth()->id(),
                'type'            => 'purchase',
                'qty'             => $qty,
                'previous_stock'  => $previous,
                'new_stock'       => $new,
                'reference'       => $data['bill_number'] ?? ('Reorder #' . $reorder->id),
                'notes'           => 'Received — bill: ' . ($data['vendor_name']),
            ]);

            // Mark reorder done — received + billed
            $reorder->update([
                'status'      => 'received',
                'received_at' => $reorder->received_at ?? now(),
                'received_by' => $reorder->received_by ?? auth()->id(),
                'billed_at'   => now(),
            ]);
        });

        return redirect()->back()->with('success', 'Bill saved and stock updated.');
    }

    public function destroyReorder(InventoryReorder $reorder): RedirectResponse
    {
        $reorder->delete();

        return redirect()->back()->with('success', 'Reorder deleted.');
    }

    /** GET /api/v1/inventory/search?q=humic */
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $materials = RawMaterial::query()
            ->where('is_active', true)
            ->when(strlen($q) >= 1, fn ($query) => $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('sku', 'like', "%{$q}%")
                    ->orWhere('hsn', 'like', "%{$q}%")
                    ->orWhereHas('companyNames', fn ($n) => $n->where('name', 'like', "%{$q}%"));
            }))
            ->orderBy('name')
            ->limit(15)
            ->get(['id', 'name', 'sku', 'hsn', 'gst', 'category', 'unit', 'cost_per_unit'])
            ->map(fn ($m) => [
                'id'            => (int) $m->id,
                'name'          => $m->display_name,
                'sku'           => $m->sku,
                'hsn'           => $m->hsn,
                'gst'           => (float) $m->gst,
                'category'      => $m->category,
                'unit'          => $m->unit,
                'cost_per_unit' => (float) $m->cost_per_unit,
                // kept for backward-compatibility with any older consumer
                'cost'          => (float) $m->cost_per_unit,
            ]);

        return response()->json($materials);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name'             => 'required|string|max:100|unique:inventory_categories,name',
            'color'            => 'nullable|string|max:20',
            'visible_to_sales' => 'boolean',
        ]);
        InventoryCategory::create($data);
        return redirect()->back()->with('success', 'Category created.');
    }

    public function updateCategory(Request $request, InventoryCategory $category): RedirectResponse
    {
        $data = $request->validate([
            'name'             => 'required|string|max:100|unique:inventory_categories,name,' . $category->id,
            'color'            => 'nullable|string|max:20',
            'visible_to_sales' => 'boolean',
        ]);

        $oldName = $category->name;

        DB::transaction(function () use ($category, $data, $oldName) {
            $category->update($data);

            if ($oldName !== $data['name']) {
                RawMaterial::whereRaw('LOWER(TRIM(category)) = ?', [mb_strtolower(trim($oldName))])
                    ->update(['category' => $data['name']]);
            }
        });

        return redirect()->back()->with('success', 'Category updated.');
    }

    public function destroyCategory(InventoryCategory $category): RedirectResponse
    {
        $category->delete();
        return redirect()->back()->with('success', 'Category deleted.');
    }
}
