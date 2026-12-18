<?php

namespace App\Services;

use App\Models\FillingRun;
use App\Models\InventoryPurchaseBillItem;
use App\Models\LabBatch;
use App\Models\ProductionRun;
use App\Models\RawMaterial;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Where batches come from.
 *
 * Anything made here raises its own batch the moment the run is recorded: the
 * batch number already exists, it is our own manufacture, and a batch nobody
 * remembered to enter is a batch nobody tested.
 *
 * Material coming in is different. The batch number is the supplier's, printed
 * on the drum, and no part of the bill carries it — so incoming lines are
 * listed as waiting and somebody raises them with the number in front of them.
 */
class LabBatches
{
    /** Raise the batch for something we just made, if it has not got one. */
    public function raiseFrom(Model $source): ?LabBatch
    {
        $details = match (true) {
            $source instanceof ProductionRun => $this->fromProductionRun($source),
            $source instanceof FillingRun    => $this->fromFillingRun($source),
            default                          => null,
        };

        if ($details === null) {
            return null;
        }

        if ($this->batchFor($source) !== null) {
            return null;
        }

        return LabBatch::create(array_merge([
            'source_type' => $source::class,
            'source_id'   => $source->getKey(),
            'status'      => LabBatch::QUARANTINE,
        ], $details));
    }

    /**
     * The same, but never allowed to bring down whatever it was raised from.
     *
     * A production run that fails to save because the lab module is unhappy
     * would be a worse bug than a missing batch, so the run stands and the
     * failure goes to the log.
     */
    public function raiseQuietly(Model $source): ?LabBatch
    {
        try {
            return $this->raiseFrom($source);
        } catch (\Throwable $e) {
            Log::warning('Could not raise a lab batch for '.$source::class.' #'.$source->getKey().': '.$e->getMessage());

            return null;
        }
    }

    public function batchFor(Model $source): ?LabBatch
    {
        return LabBatch::query()
            ->where('source_type', $source::class)
            ->where('source_id', $source->getKey())
            ->first();
    }

    /**
     * Lines of incoming material with no batch raised against them yet.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    public function awaitingIncoming(int $limit = 50): \Illuminate\Support\Collection
    {
        $raised = LabBatch::query()
            ->where('source_type', InventoryPurchaseBillItem::class)
            ->pluck('source_id')
            ->all();

        return InventoryPurchaseBillItem::query()
            ->with('inventoryPurchaseBill:id,vendor_name,bill_number,bill_date')
            ->whereNotIn('id', $raised)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (InventoryPurchaseBillItem $item) => [
                'id'            => $item->id,
                'material_name' => $item->material_name,
                'raw_material_id' => $item->raw_material_id,
                'qty'           => (float) $item->qty,
                'unit'          => $item->unit,
                'vendor_name'   => $item->inventoryPurchaseBill?->vendor_name,
                'bill_number'   => $item->inventoryPurchaseBill?->bill_number,
                'bill_date'     => $item->inventoryPurchaseBill?->bill_date?->toDateString(),
                // The bill may already carry these; the lab can correct them.
                'manufactured_on' => $item->mfg_date?->toDateString(),
                'expires_on'      => $item->expiry_date?->toDateString(),
            ]);
    }

    /**
     * Raise the batch for one line of incoming material, with the supplier's
     * own batch number.
     *
     * @param  array<string, mixed>  $details
     */
    public function raiseIncoming(InventoryPurchaseBillItem $item, array $details): LabBatch
    {
        $item->loadMissing('inventoryPurchaseBill');

        return LabBatch::create(array_merge([
            'source_type'  => InventoryPurchaseBillItem::class,
            'source_id'    => $item->id,
            'subject_type' => $item->raw_material_id ? RawMaterial::class : null,
            'subject_id'   => $item->raw_material_id,
            'subject_name' => $item->material_name,
            'quantity'     => (float) $item->qty,
            'unit'         => $item->unit,
            'vendor_name'     => $item->inventoryPurchaseBill?->vendor_name,
            'manufactured_on' => $item->mfg_date?->toDateString(),
            'expires_on'      => $item->expiry_date?->toDateString(),
            'status'          => LabBatch::QUARANTINE,
        ], $details));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fromProductionRun(ProductionRun $run): ?array
    {
        if (($run->batch_number ?? '') === '') {
            return null;
        }

        $run->loadMissing('bom');
        $outputId = $run->bom?->output_raw_material_id;

        return [
            'batch_number'    => $run->batch_number,
            'subject_type'    => $outputId ? RawMaterial::class : null,
            'subject_id'      => $outputId,
            'subject_name'    => $run->bom_name ?: ($run->bom?->name ?? 'Production'),
            'quantity'        => (float) ($run->batch_size ?? 0) * (float) ($run->batch_count ?? 1),
            'unit'            => $run->batch_unit,
            'manufactured_on' => $run->created_at?->toDateString() ?? now()->toDateString(),
            'created_by'      => $run->user_id,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fromFillingRun(FillingRun $run): ?array
    {
        $run->loadMissing('fillingRecipe');
        $outputId = $run->fillingRecipe?->output_raw_material_id;

        return [
            // Filling runs carry no number of their own, so one is made from
            // the run itself — stable, and never two the same.
            'batch_number'    => 'FR-'.str_pad((string) $run->id, 5, '0', STR_PAD_LEFT),
            'subject_type'    => $outputId ? RawMaterial::class : null,
            'subject_id'      => $outputId,
            'subject_name'    => trim(($run->our_brand ?: 'Filling').' '.($run->packing_size ?? '')),
            'quantity'        => (float) ($run->quantity ?? 0),
            'unit'            => 'bottles',
            'manufactured_on' => $run->created_at?->toDateString() ?? now()->toDateString(),
            'created_by'      => $run->user_id,
        ];
    }
}
