<?php

namespace App\Http\Controllers;

use App\Models\FinishedGood;
use App\Models\InventoryPurchaseBillItem;
use App\Models\LabBatch;
use App\Models\LabTest;
use App\Models\RawMaterial;
use App\Models\User;
use App\Services\LabNavigation;
use App\Services\LabBatches;
use App\Services\LabTesting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Batches: what is in quarantine, what has been released, and what failed.
 *
 * Nothing here stops anybody working. A batch that has not been released, or
 * that failed, is flagged wherever it shows up and that is all — the office
 * decided that the lab should warn rather than block, and the authority to
 * release is in place for the day they want it to bite.
 */
class LabBatchController extends Controller
{
    public static function canView(?User $user): bool
    {
        return (bool) $user?->can('lab.view') || self::canManage($user);
    }

    public static function canManage(?User $user): bool
    {
        return (bool) $user?->can('lab.manage');
    }

    /** Releasing a batch is its own authority, as granting credit is. */
    public static function canRelease(?User $user): bool
    {
        return (bool) $user?->can('lab.release');
    }

    public function index(Request $request, LabBatches $batches, LabTesting $testing): Response
    {
        $user = $request->user();
        abort_unless(self::canView($user), 403);

        $rows = LabBatch::query()
            ->with(['samples', 'tests.results', 'decidedBy:id,name'])
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->map(fn (LabBatch $batch) => $this->asRow($batch, $testing));

        return Inertia::render('erp/lab/batches', [
            'pageTitle'  => 'Batches',
            'labTabs'    => LabNavigation::tabsFor($user),
            'labTab'     => 'batches',
            'batches'    => $rows,
            'awaiting'   => self::canManage($user) ? $batches->awaitingIncoming() : [],
            'statuses'   => LabBatch::STATUSES,
            'origins'    => LabTest::ORIGINS,
            'purposes'   => \App\Models\LabSample::PURPOSES,
            'subjects'   => $this->subjectOptions(),
            'canManage'  => self::canManage($user),
            'canRelease' => self::canRelease($user),
            'canIssueCoa' => LabCoaController::canIssue($user),
            'summary'    => [
                'quarantine' => $rows->where('status', LabBatch::QUARANTINE)->count(),
                'released'   => $rows->where('status', LabBatch::RELEASED)->count(),
                'rejected'   => $rows->where('status', LabBatch::REJECTED)->count(),
                'hold'       => $rows->where('status', LabBatch::HOLD)->count(),
                'untested'   => $rows->where('tested', false)->count(),
            ],
        ]);
    }

    /** A batch entered by hand, for anything the system did not raise itself. */
    public function store(Request $request): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $data = $this->validated($request);
        [$subjectType, $subjectId, $subjectName] = $this->subject($data);

        $batch = LabBatch::create([
            'batch_number'    => $data['batch_number'],
            'subject_type'    => $subjectType,
            'subject_id'      => $subjectId,
            'subject_name'    => $subjectName,
            'quantity'        => $data['quantity'] ?? null,
            'unit'            => $data['unit'] ?? null,
            'manufactured_on' => $data['manufactured_on'] ?? null,
            'expires_on'      => $data['expires_on'] ?? null,
            'vendor_name'     => $data['vendor_name'] ?? null,
            'notes'           => $data['notes'] ?? null,
            'status'          => LabBatch::QUARANTINE,
            'created_by'      => $request->user()->id,
        ]);

        return redirect()->back()->with('success', "Batch {$batch->batch_number} raised, in quarantine.");
    }

    /** Raise the batch for a line of material that has come in. */
    public function storeIncoming(Request $request, LabBatches $batches): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $data = $request->validate([
            'item_id'         => ['required', 'integer', 'exists:inventory_purchase_bill_items,id'],
            'batch_number'    => ['required', 'string', 'max:100'],
            'manufactured_on' => ['nullable', 'date'],
            'expires_on'      => ['nullable', 'date', 'after_or_equal:manufactured_on'],
            'notes'           => ['nullable', 'string', 'max:2000'],
        ]);

        $item = InventoryPurchaseBillItem::findOrFail($data['item_id']);

        $batch = $batches->raiseIncoming($item, array_filter([
            'batch_number'    => $data['batch_number'],
            'manufactured_on' => $data['manufactured_on'] ?? null,
            'expires_on'      => $data['expires_on'] ?? null,
            'notes'           => $data['notes'] ?? null,
            'created_by'      => $request->user()->id,
        ], fn ($value) => $value !== null));

        return redirect()->back()->with(
            'success',
            "Batch {$batch->batch_number} of {$batch->subject_name} raised, in quarantine.",
        );
    }

    public function update(Request $request, LabBatch $batch): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $data = $this->validated($request);
        [$subjectType, $subjectId, $subjectName] = $this->subject($data);

        $batch->update([
            'batch_number'    => $data['batch_number'],
            'subject_type'    => $subjectType,
            'subject_id'      => $subjectId,
            'subject_name'    => $subjectName,
            'quantity'        => $data['quantity'] ?? null,
            'unit'            => $data['unit'] ?? null,
            'manufactured_on' => $data['manufactured_on'] ?? null,
            'expires_on'      => $data['expires_on'] ?? null,
            'vendor_name'     => $data['vendor_name'] ?? null,
            'notes'           => $data['notes'] ?? null,
        ]);

        return redirect()->back()->with('success', "Batch {$batch->batch_number} updated.");
    }

    /**
     * Release, reject, or put on hold.
     *
     * The reason is required, not optional: a batch that was released over a
     * failed test and cannot say why is the one that gets asked about later.
     */
    public function decide(Request $request, LabBatch $batch, LabTesting $testing): RedirectResponse
    {
        abort_unless(self::canRelease($request->user()), 403);

        $data = $request->validate([
            'status' => ['required', Rule::in([LabBatch::RELEASED, LabBatch::REJECTED, LabBatch::HOLD, LabBatch::QUARANTINE])],
            'note'   => ['required', 'string', 'max:2000'],
        ], [
            'note.required' => 'Say why. It is the part somebody will want to read later.',
        ]);

        $batch->update([
            'status'        => $data['status'],
            'decision_note' => $data['note'],
            'decided_by'    => $request->user()->id,
            'decided_at'    => now(),
        ]);

        $message = "Batch {$batch->batch_number} ".match ($data['status']) {
            LabBatch::RELEASED   => 'released for use.',
            LabBatch::REJECTED   => 'rejected.',
            LabBatch::HOLD       => 'put on hold.',
            default              => 'put back into quarantine.',
        };

        // Worth saying out loud rather than leaving in the record.
        if ($data['status'] === LabBatch::RELEASED) {
            $batch->loadMissing('tests.results');

            $failed = $batch->tests->first(fn (LabTest $test) => $test->verdict === LabTest::FAIL);

            if ($failed) {
                $message .= ' Note that a test on this batch failed'
                    .($testing->hasCriticalFailure($failed) ? ' on a critical parameter' : '')
                    .'; your reason is on the record.';
            }
        }

        return redirect()->back()->with('success', $message);
    }

    public function destroy(Request $request, LabBatch $batch): RedirectResponse
    {
        abort_unless(self::canManage($request->user()), 403);

        $number = $batch->batch_number;
        $batch->delete();

        return redirect()->back()->with('success', "Batch {$number} removed.");
    }

    /**
     * @return array<string, mixed>
     */
    private function asRow(LabBatch $batch, LabTesting $testing): array
    {
        $tests = $batch->tests;

        // What our own bench says is the batch's verdict. An outside report
        // and a supplier's certificate are shown, but ours is the one that
        // stands for the batch.
        $latest = $tests->where('origin', LabTest::IN_HOUSE)->sortByDesc('id')->first()
            ?? $tests->sortByDesc('id')->first();

        $spec = $testing->standingSpec($batch->subject_type, $batch->subject_id);

        return [
            'id'              => $batch->id,
            'batch_number'    => $batch->batch_number,
            'subject_name'    => $batch->subject_name,
            'subject_type'    => $batch->subject_type === RawMaterial::class ? 'material' : 'other',
            'subject_id'      => $batch->subject_id,
            'source'          => $this->sourceLabel($batch),
            'quantity'        => $batch->quantity === null ? null : (float) $batch->quantity,
            'unit'            => $batch->unit,
            'manufactured_on' => $batch->manufactured_on?->toDateString(),
            'expires_on'      => $batch->expires_on?->toDateString(),
            'expired'         => $batch->hasExpired(),
            'vendor_name'     => $batch->vendor_name,
            'status'          => $batch->status,
            'status_label'    => $batch->statusLabel(),
            'decision_note'   => $batch->decision_note,
            'decided_by'      => $batch->decidedBy?->name,
            'decided_at'      => $batch->decided_at?->toDateTimeString(),
            'notes'           => $batch->notes,
            'tested'          => $tests->where('origin', LabTest::IN_HOUSE)->isNotEmpty(),
            'verdict'         => $latest?->verdict,
            'comparison'      => $testing->comparison($batch),
            // Why a certificate cannot be issued, so the screen says the same
            // thing the download would.
            'coa_refusal'     => LabCoaController::refusal($batch),
            // The parameters a certificate is filled in against, before any
            // test exists to key the readings by.
            'spec_parameters' => ($spec?->limits ?? collect())->map(fn ($limit) => [
                'parameter_name' => $limit->parameter_name,
                'unit'           => $limit->unit,
                'min_value'      => $limit->min_value === null ? null : (float) $limit->min_value,
                'max_value'      => $limit->max_value === null ? null : (float) $limit->max_value,
                'is_critical'    => $limit->is_critical,
            ])->values(),
            'samples'         => $batch->samples->map(fn ($sample) => [
                'id'          => $sample->id,
                'sample_code' => $sample->sample_code,
                'purpose'     => $sample->purpose,
                'purpose_label' => $sample->purposeLabel(),
                'drawn_at'    => $sample->drawn_at?->toDateString(),
                'location'    => $sample->location,
            ])->values(),
            'tests' => $tests->sortByDesc('id')->values()->map(fn (LabTest $test) => [
                'id'            => $test->id,
                'origin'        => $test->origin,
                'origin_label'  => $test->originLabel(),
                'status'        => $test->status,
                'verdict'       => $test->verdict,
                'lab_sample_id' => $test->lab_sample_id,
                'completed_at'  => $test->completed_at?->toDateString(),
                'remarks'       => $test->remarks,
                'lab_name'      => $test->lab_name,
                'reference_no'  => $test->reference_no,
                'sent_on'       => $test->sent_on?->toDateString(),
                'received_on'   => $test->received_on?->toDateString(),
                'cost'          => $test->cost === null ? null : (float) $test->cost,
                'report_name'   => $test->report_name,
                'has_report'    => (bool) $test->report_file,
                'is_vendor_claim' => $test->isVendorClaim(),
                'results'       => $test->results->map(fn ($r) => [
                    'id'             => $r->id,
                    'parameter_name' => $r->parameter_name,
                    'unit'           => $r->unit,
                    'value_number'   => $r->value_number === null ? null : (float) $r->value_number,
                    'value_text'     => $r->value_text,
                    'min_value'      => $r->min_value === null ? null : (float) $r->min_value,
                    'max_value'      => $r->max_value === null ? null : (float) $r->max_value,
                    'is_critical'    => $r->is_critical,
                    'verdict'        => $r->verdict,
                ])->values(),
            ]),
        ];
    }

    private function sourceLabel(LabBatch $batch): string
    {
        return match ($batch->source_type) {
            \App\Models\ProductionRun::class       => 'Production',
            \App\Models\FillingRun::class          => 'Filling',
            InventoryPurchaseBillItem::class       => 'Incoming',
            \App\Models\RndTrial::class            => 'R&D trial',
            default                                => 'Entered by hand',
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: ?string, 1: ?int, 2: string}
     */
    private function subject(array $data): array
    {
        $type = $data['subject_type'] ?? null;
        $id = $data['subject_id'] ?? null;

        $class = match ($type) {
            'material'      => RawMaterial::class,
            'finished_good' => FinishedGood::class,
            default         => null,
        };

        if ($class === null || $id === null) {
            return [null, null, $data['subject_name'] ?? 'Unnamed'];
        }

        $row = $class::query()->whereKey($id)->first();

        return [$class, (int) $id, (string) ($row?->display_name ?? $row?->name ?? ($data['subject_name'] ?? 'Unnamed'))];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'batch_number'    => ['required', 'string', 'max:100'],
            'subject_type'    => ['nullable', Rule::in(['material', 'finished_good'])],
            'subject_id'      => ['nullable', 'integer', 'required_with:subject_type'],
            'subject_name'    => ['nullable', 'string', 'max:255'],
            'quantity'        => ['nullable', 'numeric', 'min:0'],
            'unit'            => ['nullable', 'string', 'max:20'],
            'manufactured_on' => ['nullable', 'date'],
            'expires_on'      => ['nullable', 'date', 'after_or_equal:manufactured_on'],
            'vendor_name'     => ['nullable', 'string', 'max:255'],
            'notes'           => ['nullable', 'string', 'max:2000'],
        ], [
            'expires_on.after_or_equal' => 'An expiry before the date of manufacture is a typo.',
        ]);
    }

    /**
     * @return array<string, array<int, array{value: int, label: string}>>
     */
    private function subjectOptions(): array
    {
        return [
            'material' => RawMaterial::query()
                ->with('companyNames')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (RawMaterial $m) => ['value' => $m->id, 'label' => $m->display_name ?? $m->name])
                ->values()
                ->all(),
            'finished_good' => FinishedGood::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (FinishedGood $g) => ['value' => $g->id, 'label' => $g->name])
                ->values()
                ->all(),
        ];
    }
}
