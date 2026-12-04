<?php

namespace App\Http\Controllers;

use App\Models\Bom;
use App\Models\FinishedGood;
use App\Models\InventoryCategory;
use App\Models\InventoryTransaction;
use App\Models\ProductionRun;
use App\Models\RawMaterial;
use App\Models\Role;
use App\Services\LowStockAlertService;
use App\Services\RecordChangeLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class BomController extends Controller
{
    public function index(): Response
    {
        $boms = Bom::query()
            ->with(['items.rawMaterial:id,name,description,unit,density,potency,stock_qty,cost_per_unit', 'outputMaterial:id,name,description,unit,stock_qty,min_stock,category'])
            ->orderBy('name')
            ->get();

        $materials  = RawMaterial::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'description', 'unit', 'density', 'potency', 'stock_qty', 'cost_per_unit', 'category']);
        $categories = InventoryCategory::orderBy('name')->pluck('name');

        $productionRuns = ProductionRun::query()
            ->with('user:id,name')
            ->latest()
            ->limit(300)
            ->get(['id', 'batch_number', 'bom_id', 'bom_name', 'user_id', 'batch_count', 'batch_size', 'batch_unit', 'total_cost', 'notes', 'items', 'created_at']);

        return Inertia::render('erp/bom/index', [
            'pageTitle'      => 'Bill of Materials',
            'boms'           => $boms,
            'materials'      => $materials,
            'categories'     => $categories,
            'productionRuns' => $productionRuns,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name'                   => 'required|string|max:255',
            'category'               => 'nullable|string|max:100',
            'packing_size'           => 'nullable|string|max:50',
            'batch_size'             => 'required|numeric|min:0.001',
            'batch_unit'             => 'required|string|max:20',
            'output_raw_material_id' => 'nullable|exists:raw_materials,id',
            'output_category'        => 'nullable|string|max:100',
            'notes'                  => 'nullable|string|max:1000',
            'items'                  => 'array',
            'items.*.raw_material_id' => 'required|exists:raw_materials,id',
            'items.*.qty_per_batch'  => 'required|numeric|min:0.001',
            'items.*.base_potency'   => 'nullable|numeric|min:0.001|max:100',
            'items.*.unit'           => 'nullable|string|max:20',
            'charges'                => 'array',
            'charges.*.label'        => 'required|string|max:100',
            'charges.*.amount'       => 'required|numeric|min:0',
        ]);

        return DB::transaction(function () use ($data) {
            // BOM name always follows its linked output product (like Filling recipes).
            if (! empty($data['output_raw_material_id'])) {
                $outputMat = RawMaterial::find($data['output_raw_material_id']);
                if ($outputMat) {
                    $data['name'] = $outputMat->name;
                }
            }

            $bom = Bom::create([
                'name'                   => $data['name'],
                'category'               => $data['category'] ?? null,
                'packing_size'           => $data['packing_size'] ?? null,
                'batch_size'             => $data['batch_size'],
                'batch_unit'             => $data['batch_unit'],
                'output_raw_material_id' => $data['output_raw_material_id'] ?? null,
                'notes'                  => $data['notes'] ?? null,
                'charges'                => $this->normalizeCharges($data['charges'] ?? []),
            ]);

            // Update output material's category if provided
            if (! empty($data['output_raw_material_id']) && isset($data['output_category'])) {
                RawMaterial::where('id', $data['output_raw_material_id'])
                    ->update(['category' => $data['output_category'] ?: null]);
            }

            foreach ($data['items'] ?? [] as $item) {
                $bom->items()->create([
                    'raw_material_id' => $item['raw_material_id'],
                    'qty_per_batch'   => $item['qty_per_batch'],
                    'base_potency'    => $item['base_potency'] ?? null,
                    'unit'            => $item['unit'] ?? null,
                ]);
            }

            return redirect()->back()->with('success', 'BOM created.');
        });
    }

    public function update(Request $request, Bom $bom): RedirectResponse
    {
        $data = $request->validate([
            'name'                   => 'required|string|max:255',
            'category'               => 'nullable|string|max:100',
            'packing_size'           => 'nullable|string|max:50',
            'batch_size'             => 'required|numeric|min:0.001',
            'batch_unit'             => 'required|string|max:20',
            'output_raw_material_id' => 'nullable|exists:raw_materials,id',
            'output_category'        => 'nullable|string|max:100',
            'notes'                  => 'nullable|string|max:1000',
            'is_active'              => 'boolean',
            'items'                  => 'array',
            'items.*.raw_material_id' => 'required|exists:raw_materials,id',
            'items.*.qty_per_batch'  => 'required|numeric|min:0.001',
            'items.*.base_potency'   => 'nullable|numeric|min:0.001|max:100',
            'items.*.unit'           => 'nullable|string|max:20',
            'charges'                => 'array',
            'charges.*.label'        => 'required|string|max:100',
            'charges.*.amount'       => 'required|numeric|min:0',
        ]);

        return DB::transaction(function () use ($data, $bom, $request) {
            $bom->loadMissing('outputMaterial:id,name');
            $fieldsBefore = $this->bomFields($bom);
            $itemsBefore  = $this->bomItems($bom);

            // BOM name always follows its linked output product (like Filling recipes).
            if (! empty($data['output_raw_material_id'])) {
                $outputMat = RawMaterial::find($data['output_raw_material_id']);
                if ($outputMat) {
                    $data['name'] = $outputMat->name;
                }
            }

            $bom->update([
                'name'                   => $data['name'],
                'category'               => $data['category'] ?? null,
                'packing_size'           => $data['packing_size'] ?? null,
                'batch_size'             => $data['batch_size'],
                'batch_unit'             => $data['batch_unit'],
                'output_raw_material_id' => $data['output_raw_material_id'] ?? null,
                'notes'                  => $data['notes'] ?? null,
                'charges'                => $this->normalizeCharges($data['charges'] ?? []),
                'is_active'              => $data['is_active'] ?? true,
            ]);

            // Update output material's category if provided
            if (! empty($data['output_raw_material_id']) && isset($data['output_category'])) {
                RawMaterial::where('id', $data['output_raw_material_id'])
                    ->update(['category' => $data['output_category'] ?: null]);
            }

            $bom->items()->delete();
            foreach ($data['items'] ?? [] as $item) {
                $bom->items()->create([
                    'raw_material_id' => $item['raw_material_id'],
                    'qty_per_batch'   => $item['qty_per_batch'],
                    'base_potency'    => $item['base_potency'] ?? null,
                    'unit'            => $item['unit'] ?? null,
                ]);
            }

            // Record what this edit actually touched, for the "Updated" note.
            $bom->refresh()->loadMissing('outputMaterial:id,name');
            $changes = RecordChangeLog::build(
                $fieldsBefore,
                $this->bomFields($bom),
                $itemsBefore,
                $this->bomItems($bom),
                $request->user()?->name,
            );

            if ($changes) {
                $bom->forceFill(['last_changes' => $changes])->save();
            }

            return redirect()->back()->with('success', 'BOM updated.');
        });
    }

    public function destroy(Request $request, Bom $bom): RedirectResponse
    {
        $user  = $request->user();
        $perms = $user?->permissions ?? [];
        if (! $user?->hasRole(Role::ADMIN) && ! in_array('bom_delete', $perms)) {
            abort(403);
        }

        $bom->delete();

        return redirect()->back()->with('success', 'BOM deleted.');
    }

    public function renameCategory(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Role::ADMIN), 403);
        $data = $request->validate([
            'old_name' => 'required|string|max:100',
            'new_name' => 'required|string|max:100',
        ]);
        Bom::where('category', $data['old_name'])->update(['category' => $data['new_name']]);
        return redirect()->back()->with('success', 'Category renamed.');
    }

    public function deleteCategory(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasRole(Role::ADMIN), 403);
        $data = $request->validate(['name' => 'required|string|max:100']);
        Bom::where('category', $data['name'])->update(['category' => null]);
        return redirect()->back()->with('success', 'Category removed from all BOMs.');
    }

    public function runProduction(Request $request, Bom $bom): RedirectResponse
    {
        $data = $request->validate([
            'batch_count'  => 'required|numeric|min:0.001',
            'batch_number' => 'nullable|string|max:50',
            'notes'        => 'nullable|string|max:500',
            // Assay % of the lot actually being used, keyed by raw material id.
            'potencies'    => 'nullable|array',
            'potencies.*'  => 'nullable|numeric|min:0.001|max:100',
        ]);

        $batchCount = (float) $data['batch_count'];

        // Auto-generate batch number if not provided
        $batchNumber = trim($data['batch_number'] ?? '');
        if ($batchNumber === '') {
            $words  = preg_split('/\s+/', trim($bom->name), -1, PREG_SPLIT_NO_EMPTY);
            $prefix = count($words) > 1
                ? strtoupper(implode('', array_map(fn ($w) => $w[0], $words)))
                : strtoupper(substr($bom->name, 0, 3));
            $today      = now()->format('Ymd');
            $todayCount = ProductionRun::whereDate('created_at', now()->toDateString())->count();
            $batchNumber = $prefix . '-' . $today . '-' . str_pad($todayCount + 1, 3, '0', STR_PAD_LEFT);
        }

        return DB::transaction(function () use ($bom, $batchCount, $batchNumber, $data, $request) {
            $shortfalls = [];

            foreach ($bom->items()->with('rawMaterial')->get() as $item) {
                $itemUnit  = $item->unit ?: $item->rawMaterial->unit;
                $potencyMul = $this->potencyFactor(
                    $this->basePotency($item),
                    $this->runPotency($item, $data['potencies'] ?? []),
                );
                $required  = $this->convertQty((float) $item->qty_per_batch * $batchCount * $potencyMul, $itemUnit, $item->rawMaterial->unit, $item->rawMaterial->density ? (float) $item->rawMaterial->density : null);
                $available = (float) $item->rawMaterial->stock_qty;

                if ($available < $required) {
                    $shortfalls[] = "{$item->rawMaterial->name}: need {$required} {$item->rawMaterial->unit}, have {$available}";
                }
            }

            if ($shortfalls) {
                return redirect()->back()->with('error', 'Insufficient stock: ' . implode('; ', $shortfalls));
            }

            $runItems  = [];
            $totalCost = 0.0;

            foreach ($bom->items()->with('rawMaterial')->get() as $item) {
                $itemUnit    = $item->unit ?: $item->rawMaterial->unit;
                $matUnit     = $item->rawMaterial->unit;
                $qtyUsed     = (float) $item->qty_per_batch * $batchCount * $this->potencyFactor(
                    $this->basePotency($item),
                    $this->runPotency($item, $data['potencies'] ?? []),
                );
                $qtyDeducted = $this->convertQty($qtyUsed, $itemUnit, $matUnit, $item->rawMaterial->density ? (float) $item->rawMaterial->density : null);
                $cost        = $qtyDeducted * (float) $item->rawMaterial->cost_per_unit;

                $item->rawMaterial->decrement('stock_qty', $qtyDeducted);

                InventoryTransaction::create([
                    'raw_material_id' => $item->rawMaterial->id,
                    'user_id'         => $request->user()?->id,
                    'type'            => 'issue',
                    'qty'             => $qtyDeducted,
                    'reference'       => "BOM Run: {$bom->name} × {$batchCount}",
                    'notes'           => $data['notes'] ?? null,
                ]);

                $item->rawMaterial->refresh();
                (new LowStockAlertService())->checkAndAlert($item->rawMaterial);

                $runItems[] = [
                    'name'         => $item->rawMaterial->name,
                    'qty_used'     => $qtyUsed,
                    'item_unit'    => $itemUnit,
                    'qty_deducted' => $qtyDeducted,
                    'mat_unit'     => $matUnit,
                    'cost'         => $cost,
                ];
                $totalCost += $cost;
            }

            // Apply extra per-batch charges (man power, electricity, etc.) scaled by batch count.
            $runCharges = [];
            foreach ($this->normalizeCharges($bom->charges ?? []) as $charge) {
                $lineTotal   = (float) $charge['amount'] * $batchCount;
                $totalCost  += $lineTotal;
                $runCharges[] = [
                    'label'  => $charge['label'],
                    'amount' => (float) $charge['amount'],
                    'total'  => $lineTotal,
                ];
            }

            ProductionRun::create([
                'batch_number' => $batchNumber,
                'bom_id'       => $bom->id,
                'bom_name'     => $bom->name,
                'user_id'      => $request->user()?->id,
                'batch_count'  => $batchCount,
                'batch_size'   => $bom->batch_size,
                'batch_unit'   => $bom->batch_unit,
                'total_cost'   => $totalCost,
                'notes'        => $data['notes'] ?? null,
                'items'        => $runItems,
                'charges'      => $runCharges,
            ]);

            // Add produced quantity to finished goods (semi-finished stock)
            $yieldTotal = (float) $bom->batch_size * $batchCount;

            FinishedGood::create([
                'bom_id'       => $bom->id,
                'created_by'   => $request->user()?->id,
                'name'         => $bom->name,
                'packing_size' => $bom->packing_size,
                'batch_ref'    => $batchNumber,
                'quantity'     => $yieldTotal,
                'unit'         => $bom->batch_unit,
                'notes'        => $data['notes'] ?? null,
                'source'       => 'production',
            ]);

            // Also add output to inventory stock if linked
            if ($bom->output_raw_material_id) {
                $output = \App\Models\RawMaterial::find($bom->output_raw_material_id);
                if ($output) {
                    $prevStock   = (float) $output->stock_qty;
                    $newStock    = $prevStock + $yieldTotal;
                    $costPerUnit = $yieldTotal > 0 ? round($totalCost / $yieldTotal, 4) : 0;

                    $output->stock_qty = $newStock;
                    if ($costPerUnit > 0) {
                        $output->cost_per_unit = $costPerUnit;
                    }
                    $output->save();

                    InventoryTransaction::create([
                        'raw_material_id' => $output->id,
                        'user_id'         => $request->user()?->id,
                        'type'            => 'purchase',
                        'qty'             => $yieldTotal,
                        'previous_stock'  => $prevStock,
                        'new_stock'       => $newStock,
                        'cost_per_unit'   => $costPerUnit > 0 ? $costPerUnit : null,
                        'reference'       => "BOM Run: {$batchNumber}",
                        'notes'           => $data['notes'] ?? null,
                    ]);
                }
            }

            return redirect()->back()->with('success', "Production run {$batchNumber} completed. Raw materials deducted." .
                ($bom->output_raw_material_id ? " Output added to inventory." : ''));
        });
    }

    public function destroyRun(Request $request, ProductionRun $run): RedirectResponse
    {
        $user  = $request->user();
        $perms = $user?->permissions ?? [];
        if (! $user?->hasRole(Role::ADMIN) && ! in_array('bom_delete', $perms)) {
            abort(403);
        }

        DB::transaction(function () use ($run) {
            // Reverse stock deductions
            foreach ($run->items as $item) {
                $material = \App\Models\RawMaterial::named($item['name'])->first();
                if ($material) {
                    $material->increment('stock_qty', $item['qty_deducted']);

                    InventoryTransaction::create([
                        'raw_material_id' => $material->id,
                        'user_id'         => request()->user()?->id,
                        'type'            => 'receive',
                        'qty'             => $item['qty_deducted'],
                        'reference'       => "Reversed: BOM Run {$run->batch_number}",
                        'notes'           => "Production run deleted — stock restored",
                    ]);
                }
            }

            // Remove linked finished good entry
            \App\Models\FinishedGood::where('batch_ref', $run->batch_number)
                ->where('bom_id', $run->bom_id)
                ->where('source', 'production')
                ->delete();

            $run->delete();
        });

        return redirect()->back()->with('success', "Production run {$run->batch_number} deleted and stock reversed.");
    }

    /**
     * Keep only valid {label, amount} charge rows with a non-empty label.
     *
     * @param  array<int, mixed>  $charges
     * @return array<int, array{label: string, amount: float}>
     */
    private function normalizeCharges(array $charges): array
    {
        $clean = [];
        foreach ($charges as $charge) {
            $label = trim((string) ($charge['label'] ?? ''));
            if ($label === '') continue;
            $clean[] = ['label' => $label, 'amount' => (float) ($charge['amount'] ?? 0)];
        }

        return $clean;
    }

    // Convert qty between compatible units (weight: kg/g/mg; volume: L/mL).
    /** Header fields we track for the "what changed" note, labelled for people. */
    private function bomFields(Bom $bom): array
    {
        return [
            'Name'         => $bom->name,
            'Category'     => $bom->category,
            'Packing Size' => $bom->packing_size,
            'Batch Size'   => $bom->batch_size,
            'Batch Unit'   => $bom->batch_unit,
            'Output Product' => $bom->outputMaterial?->name,
            'Notes'        => $bom->notes,
            'Charges'      => collect($bom->charges ?? [])
                ->map(fn ($c) => ($c['label'] ?? '').' ₹'.($c['amount'] ?? 0))
                ->sort()->implode(', '),
            'Active'       => (bool) $bom->is_active,
        ];
    }

    /** Ingredients keyed by material, each summarised so a diff reads well. */
    private function bomItems(Bom $bom): array
    {
        $items = $bom->items()->get();

        // A change log records what happened, so the material's name must not
        // depend on which company is looking at it.
        $materials = RawMaterial::withoutGlobalScopes()
            ->whereIn('id', $items->pluck('raw_material_id'))
            ->get(['id', 'name', 'unit'])
            ->keyBy('id');

        return $items
            ->mapWithKeys(function ($i) use ($materials) {
                $mat = $materials->get($i->raw_material_id);

                return [$i->raw_material_id => [
                    // The line remembers what the material was called, so a
                    // change log still reads properly after it is deleted.
                    'name'    => $mat?->name ?? $i->material_name ?? "Material #{$i->raw_material_id}",
                    'summary' => self::num($i->qty_per_batch)
                        .' '.($i->unit ?: $mat?->unit)
                        .($i->base_potency ? ' @ '.self::num($i->base_potency).'%' : ''),
                ]];
            })
            ->all();
    }

    /** Trim the trailing zeros Eloquent's decimal casts add. */
    private static function num(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * Technical materials are bought at varying assay (70%, 90%, 95%…).
     * When a BOM item declares the assay its quantity was written for,
     * scale the quantity to whatever the stock actually tests at.
     */
    /**
     * Assay the recipe quantity was written for. Falls back to the assay
     * recorded on the material, so an ordinary BOM needs no extra setup.
     */
    private function basePotency($item): ?float
    {
        if ($item->base_potency && (float) $item->base_potency > 0) {
            return (float) $item->base_potency;
        }

        return $item->rawMaterial->potency ? (float) $item->rawMaterial->potency : null;
    }

    /**
     * Assay to dose against for this run: the value entered on the run form
     * wins over whatever is stored on the material.
     */
    private function runPotency($item, array $overrides): ?float
    {
        $entered = $overrides[$item->raw_material_id] ?? null;
        if ($entered !== null && $entered !== '' && (float) $entered > 0) {
            return (float) $entered;
        }

        return $item->rawMaterial->potency ? (float) $item->rawMaterial->potency : null;
    }

    private function potencyFactor(?float $basePotency, ?float $actualPotency): float
    {
        if (! $basePotency || $basePotency <= 0) return 1.0;
        if (! $actualPotency || $actualPotency <= 0) return 1.0;

        return $basePotency / $actualPotency;
    }

    private function convertQty(float $qty, string $fromUnit, string $toUnit, ?float $density = null): float
    {
        $from = strtolower(trim($fromUnit));
        $to   = strtolower(trim($toUnit));
        if ($from === $to || $from === '' || $to === '') return $qty;

        $weight = ['kg' => 1, 'kgs' => 1, 'g' => 1e-3, 'gm' => 1e-3, 'gram' => 1e-3, 'grams' => 1e-3, 'mg' => 1e-6, 'milligram' => 1e-6, 'milligrams' => 1e-6];
        $volume = ['l' => 1, 'ltr' => 1, 'liter' => 1, 'litre' => 1, 'liters' => 1, 'litres' => 1, 'ml' => 1e-3, 'milliliter' => 1e-3, 'millilitre' => 1e-3, 'milliliters' => 1e-3, 'millilitres' => 1e-3];

        if (isset($weight[$from], $weight[$to])) return $qty * ($weight[$from] / $weight[$to]);
        if (isset($volume[$from], $volume[$to])) return $qty * ($volume[$from] / $volume[$to]);

        // Cross weight<->volume conversion via density (kg per litre)
        if ($density && $density > 0) {
            if (isset($weight[$from], $volume[$to])) {
                // weight -> kg -> litres -> target volume unit
                return ($qty * $weight[$from] / $density) / $volume[$to];
            }
            if (isset($volume[$from], $weight[$to])) {
                // volume -> litres -> kg -> target weight unit
                return ($qty * $volume[$from] * $density) / $weight[$to];
            }
        }

        return $qty;
    }
}
