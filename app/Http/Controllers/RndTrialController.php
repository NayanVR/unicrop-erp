<?php

namespace App\Http\Controllers;

use App\Models\Bom;
use App\Models\InventoryTransaction;
use App\Models\RawMaterial;
use App\Models\RndObservation;
use App\Models\RndTrial;
use App\Models\RndTrialItem;
use App\Models\User;
use App\Services\LabNavigation;
use App\Services\LowStockAlertService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * R&D: what was tried, what it cost, what was seen, and what came of it.
 *
 * A trial is kept apart from the production recipes so an experiment is never
 * mistaken for something the factory should make. What it consumes is real
 * stock all the same, because a trial whose cost is invisible is one nobody
 * can argue about afterwards.
 *
 * A trial that works is promoted into a BOM and stays on file beside it. One
 * that fails stays too, with the reason — knowing what not to do again is
 * most of what R&D is worth.
 */
class RndTrialController extends Controller
{
    public static function canManage(?User $user): bool
    {
        return (bool) $user?->can('rnd.manage');
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless(self::canManage($user), 403);

        $trials = RndTrial::query()
            ->with(['items', 'observations.user:id,name', 'owner:id,name', 'promotedBom:id,name'])
            ->orderByDesc('id')
            ->limit(300)
            ->get()
            ->map(fn (RndTrial $trial) => $this->asRow($trial));

        return Inertia::render('erp/rnd/trials', [
            'pageTitle' => 'R&D Trials',
            'labTabs'   => LabNavigation::tabsFor($user),
            'labTab'    => 'trials',
            'trials'    => $trials,
            'statuses'  => RndTrial::STATUSES,
            'outcomes'  => RndTrial::OUTCOMES,
            'materials' => RawMaterial::query()
                ->with('companyNames')
                ->orderBy('name')
                ->get(['id', 'name', 'unit', 'cost_per_unit', 'stock_qty'])
                ->map(fn (RawMaterial $m) => [
                    'value'         => $m->id,
                    'label'         => $m->display_name ?? $m->name,
                    'unit'          => $m->unit,
                    'cost_per_unit' => (float) $m->cost_per_unit,
                    'stock_qty'     => (float) $m->stock_qty,
                ])
                ->values(),
            'summary' => [
                'running'   => $trials->where('status', 'running')->count(),
                'completed' => $trials->where('status', 'completed')->count(),
                'succeeded' => $trials->where('outcome', 'succeeded')->count(),
                'promoted'  => $trials->where('promoted_bom_id', '!=', null)->count(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $data = $this->validated($request);

        $trial = RndTrial::create(array_merge($data, [
            'trial_number' => $this->nextNumber(),
            'owner_id'     => $request->user()->id,
            'status'       => $data['status'] ?? 'planned',
        ]));

        return redirect()->back()->with('success', "Trial {$trial->trial_number} opened.");
    }

    public function update(Request $request, RndTrial $trial): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $trial->update($this->validated($request));

        return redirect()->back()->with('success', "Trial {$trial->trial_number} updated.");
    }

    public function destroy(Request $request, RndTrial $trial): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        if ($trial->stock_consumed) {
            return redirect()->back()->with(
                'error',
                "Trial {$trial->trial_number} has already been charged to stock, so it is a record of "
                .'material that left the store. Abandon it instead of removing it.',
            );
        }

        $number = $trial->trial_number;
        $trial->delete();

        return redirect()->back()->with('success', "Trial {$number} removed.");
    }

    /**
     * The whole recipe at once: the lines are edited together on screen, so
     * they are saved together rather than one request per row.
     */
    public function saveItems(Request $request, RndTrial $trial): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        if ($trial->stock_consumed) {
            return redirect()->back()->with(
                'error',
                'This trial has already been charged to stock. Changing the recipe now would not '
                .'match what actually left the store.',
            );
        }

        $data = $request->validate([
            'items'                   => ['present', 'array'],
            'items.*.raw_material_id' => ['nullable', 'integer', 'exists:raw_materials,id'],
            'items.*.material_name'   => ['required_without:items.*.raw_material_id', 'nullable', 'string', 'max:255'],
            'items.*.quantity'        => ['required', 'numeric', 'min:0'],
            'items.*.unit'            => ['nullable', 'string', 'max:20'],
            'items.*.notes'           => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($trial, $data) {
            $trial->items()->delete();

            foreach (array_values($data['items']) as $index => $line) {
                $material = ($line['raw_material_id'] ?? null)
                    ? RawMaterial::find($line['raw_material_id'])
                    : null;

                $quantity = (float) $line['quantity'];

                // The rate as it stands today, so a later change in cost does
                // not rewrite what this trial cost to run.
                $rate = $material ? (float) $material->cost_per_unit : null;

                $trial->items()->create([
                    'raw_material_id' => $material?->id,
                    'material_name'   => $material?->name ?? ($line['material_name'] ?? ''),
                    'quantity'        => $quantity,
                    'unit'            => $line['unit'] ?? $material?->unit,
                    'rate'            => $rate,
                    'amount'          => $rate === null ? null : round($rate * $quantity, 2),
                    'notes'           => $line['notes'] ?? null,
                    'sort_order'      => $index,
                ]);
            }
        });

        $trial->load('items');

        return redirect()->back()->with(
            'success',
            'Recipe saved — '.$trial->items->count().' line'.($trial->items->count() === 1 ? '' : 's')
            .', ₹'.number_format($trial->materialCost(), 2).' of material.',
        );
    }

    /**
     * Take the materials out of the store.
     *
     * Once only. A trial charged twice would make the experiment look dearer
     * than it was and the store fuller than it is.
     */
    public function consume(Request $request, RndTrial $trial): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $trial->loadMissing('items');

        if ($trial->stock_consumed) {
            return redirect()->back()->with('error', 'This trial has already been charged to stock.');
        }

        if ($trial->items->isEmpty()) {
            return redirect()->back()->with('error', 'There is no recipe on this trial to take out of stock.');
        }

        $short = [];

        DB::transaction(function () use ($trial, $request, &$short) {
            foreach ($trial->items as $item) {
                $material = $item->raw_material_id ? RawMaterial::find($item->raw_material_id) : null;

                // A line typed in by hand is part of the record but is not in
                // the store, so there is nothing to take out.
                if (! $material) {
                    continue;
                }

                $quantity = (float) $item->quantity;
                $before = (float) $material->stock_qty;

                if ($before < $quantity) {
                    $short[] = $material->name;
                }

                $material->decrement('stock_qty', $quantity);
                $material->refresh();

                InventoryTransaction::create([
                    'raw_material_id' => $material->id,
                    'user_id'         => $request->user()->id,
                    'type'            => 'issue',
                    'qty'             => $quantity,
                    'previous_stock'  => $before,
                    'new_stock'       => (float) $material->stock_qty,
                    'reference'       => "R&D Trial: {$trial->trial_number}",
                    'notes'           => $trial->title,
                ]);

                (new LowStockAlertService())->checkAndAlert($material);
            }

            $trial->update([
                'stock_consumed' => true,
                'status'         => $trial->status === 'planned' ? 'running' : $trial->status,
                'started_on'     => $trial->started_on ?? now()->toDateString(),
            ]);
        });

        $message = 'Taken out of stock — ₹'.number_format($trial->materialCost(), 2).' of material.';

        if ($short !== []) {
            // Not stopped, in keeping with the rest: the lab warns, the office
            // decides. But it is said out loud.
            $message .= ' Note that the store did not hold enough '.implode(', ', $short)
                .', so the stock there now reads below zero.';
        }

        return redirect()->back()->with($short === [] ? 'success' : 'error', $message);
    }

    /** What was seen, when it was seen. */
    public function addObservation(Request $request, RndTrial $trial): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $data = $request->validate([
            'note'        => ['required', 'string', 'max:5000'],
            'observed_at' => ['nullable', 'date'],
            'photo'       => ['nullable', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf'],
        ]);

        $observation = $trial->observations()->create([
            'user_id'     => $request->user()->id,
            'note'        => $data['note'],
            'observed_at' => $data['observed_at'] ?? now(),
        ]);

        if ($photo = $request->file('photo')) {
            $observation->update([
                'file'      => $photo->store("rnd-observations/{$trial->id}", 'local'),
                'file_name' => $photo->getClientOriginalName(),
            ]);
        }

        return redirect()->back()->with('success', 'Noted.');
    }

    public function destroyObservation(Request $request, RndObservation $observation): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        if ($observation->file && Storage::disk('local')->exists($observation->file)) {
            Storage::disk('local')->delete($observation->file);
        }

        $observation->delete();

        return redirect()->back()->with('success', 'Observation removed.');
    }

    public function observationFile(Request $request, RndObservation $observation): StreamedResponse
    {
        abort_unless(self::canManage($request->user()), 403);
        abort_if(! $observation->file, 404);
        abort_if(! Storage::disk('local')->exists($observation->file), 404);

        return Storage::disk('local')->response($observation->file, $observation->file_name ?: 'observation');
    }

    /**
     * Turn a trial that worked into something the factory can make.
     *
     * Only from a trial marked as having succeeded: a bill of materials is an
     * instruction to produce, and an experiment that did not work is not one.
     * Marking the outcome is one click, so this costs nothing but a moment's
     * thought at the point where it is worth having.
     */
    public function promote(Request $request, RndTrial $trial): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $trial->loadMissing('items');

        if ($trial->isPromoted()) {
            return redirect()->back()->with(
                'error',
                "Trial {$trial->trial_number} is already a bill of materials.",
            );
        }

        if ($trial->outcome !== 'succeeded') {
            return redirect()->back()->with(
                'error',
                'Mark the trial as succeeded first. A bill of materials tells the factory to make '
                .'something, and an experiment that did not work is not an instruction.',
            );
        }

        if ($trial->items->isEmpty()) {
            return redirect()->back()->with('error', 'There is no recipe on this trial to carry over.');
        }

        $data = $request->validate([
            'name'                   => ['nullable', 'string', 'max:255'],
            'category'               => ['nullable', 'string', 'max:120'],
            'output_raw_material_id' => ['nullable', 'integer', 'exists:raw_materials,id'],
        ]);

        $bom = DB::transaction(function () use ($trial, $data) {
            $bom = Bom::create([
                'name'       => ($data['name'] ?? '') ?: $trial->title,
                'category'   => $data['category'] ?? null,
                'batch_size' => $trial->batch_size ?: $trial->items->sum(fn (RndTrialItem $i) => (float) $i->quantity),
                'batch_unit' => $trial->batch_unit ?: ($trial->items->first()?->unit ?? 'kg'),
                'output_raw_material_id' => $data['output_raw_material_id'] ?? null,
                'notes'      => "From R&D trial {$trial->trial_number}."
                    .($trial->conclusion ? ' '.$trial->conclusion : ''),
                'is_active'  => true,
            ]);

            foreach ($trial->items as $item) {
                $bom->items()->create([
                    'raw_material_id' => $item->raw_material_id,
                    'material_name'   => $item->material_name,
                    'qty_per_batch'   => $item->quantity,
                    'unit'            => $item->unit,
                    'notes'           => $item->notes,
                ]);
            }

            $trial->update(['promoted_bom_id' => $bom->id, 'promoted_at' => now()]);

            return $bom;
        });

        return redirect()->back()->with(
            'success',
            "\"{$bom->name}\" is now a bill of materials, carried over from {$trial->trial_number}. "
            .'Check its batch size and charges before the factory runs it.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function asRow(RndTrial $trial): array
    {
        return [
            'id'             => $trial->id,
            'trial_number'   => $trial->trial_number,
            'title'          => $trial->title,
            'objective'      => $trial->objective,
            'status'         => $trial->status,
            'status_label'   => $trial->statusLabel(),
            'outcome'        => $trial->outcome,
            'conclusion'     => $trial->conclusion,
            'batch_size'     => $trial->batch_size === null ? null : (float) $trial->batch_size,
            'batch_unit'     => $trial->batch_unit,
            'started_on'     => $trial->started_on?->toDateString(),
            'ended_on'       => $trial->ended_on?->toDateString(),
            'owner'          => $trial->owner?->name,
            'stock_consumed' => $trial->stock_consumed,
            'promoted_bom_id' => $trial->promoted_bom_id,
            'promoted_bom'   => $trial->promotedBom?->name,
            'material_cost'  => $trial->materialCost(),
            'notes'          => $trial->notes,
            'items'          => $trial->items->map(fn (RndTrialItem $item) => [
                'id'              => $item->id,
                'raw_material_id' => $item->raw_material_id,
                'material_name'   => $item->material_name,
                'gone'            => $item->raw_material_id === null && $item->material_name !== '',
                'quantity'        => (float) $item->quantity,
                'unit'            => $item->unit,
                'rate'            => $item->rate === null ? null : (float) $item->rate,
                'amount'          => $item->amount === null ? null : (float) $item->amount,
                'notes'           => $item->notes,
            ])->values(),
            'observations' => $trial->observations->map(fn (RndObservation $o) => [
                'id'          => $o->id,
                'note'        => $o->note,
                'observed_at' => $o->observed_at?->toDateTimeString(),
                'by'          => $o->user?->name,
                'file_name'   => $o->file_name,
                'has_file'    => (bool) $o->file,
            ])->values(),
        ];
    }

    /** RND-2612-001, counting within the month. */
    private function nextNumber(): string
    {
        $prefix = 'RND-'.now()->format('ym').'-';

        $last = RndTrial::query()
            ->where('trial_number', 'like', $prefix.'%')
            ->orderByDesc('trial_number')
            ->value('trial_number');

        $next = $last ? ((int) substr($last, -3)) + 1 : 1;

        return $prefix.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title'      => ['required', 'string', 'max:255'],
            'objective'  => ['nullable', 'string', 'max:5000'],
            'status'     => ['nullable', Rule::in(array_keys(RndTrial::STATUSES))],
            'outcome'    => ['nullable', Rule::in(array_keys(RndTrial::OUTCOMES))],
            'conclusion' => ['nullable', 'string', 'max:5000'],
            'batch_size' => ['nullable', 'numeric', 'min:0'],
            'batch_unit' => ['nullable', 'string', 'max:20'],
            'started_on' => ['nullable', 'date'],
            'ended_on'   => ['nullable', 'date', 'after_or_equal:started_on'],
            'notes'      => ['nullable', 'string', 'max:5000'],
        ], [
            'ended_on.after_or_equal' => 'A trial cannot end before it started.',
        ]);
    }
}
