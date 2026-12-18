<?php

namespace App\Http\Controllers;

use App\Models\LabBatch;
use App\Models\LabSample;
use App\Models\LabTest;
use App\Services\LabTesting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Drawing a sample, opening a test on it, and writing down what was found.
 *
 * The verdict is not typed in. It comes from the readings against the limits
 * the specification had when the test was opened, so nobody has to decide
 * under pressure whether 72.4 against a maximum of 72 is close enough.
 */
class LabTestController extends Controller
{
    private function authorise(Request $request): void
    {
        abort_unless(LabBatchController::canManage($request->user()), 403);
    }

    /** Draw a sample from a batch. */
    public function storeSample(Request $request, LabBatch $batch): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'sample_code' => ['nullable', 'string', 'max:100'],
            'purpose'     => ['required', Rule::in(array_keys(LabSample::PURPOSES))],
            'quantity'    => ['nullable', 'numeric', 'min:0'],
            'unit'        => ['nullable', 'string', 'max:20'],
            'location'    => ['nullable', 'string', 'max:255'],
            'notes'       => ['nullable', 'string', 'max:2000'],
        ]);

        $sample = $batch->samples()->create([
            'sample_code' => ($data['sample_code'] ?? '') ?: $this->nextSampleCode($batch),
            'purpose'     => $data['purpose'],
            'quantity'    => $data['quantity'] ?? null,
            'unit'        => $data['unit'] ?? $batch->unit,
            'location'    => $data['location'] ?? null,
            'notes'       => $data['notes'] ?? null,
            'drawn_by'    => $request->user()->id,
            'drawn_at'    => now(),
        ]);

        return redirect()->back()->with('success', "Sample {$sample->sample_code} drawn.");
    }

    public function destroySample(Request $request, LabSample $sample): RedirectResponse
    {
        $this->authorise($request);

        $code = $sample->sample_code;
        $sample->delete();

        return redirect()->back()->with('success', "Sample {$code} removed.");
    }

    /**
     * Open a test, with a line waiting for every parameter the standing
     * specification asks for.
     */
    public function store(Request $request, LabBatch $batch, LabTesting $testing): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'lab_sample_id' => ['nullable', 'integer', 'exists:lab_samples,id'],
            'remarks'       => ['nullable', 'string', 'max:2000'],
        ]);

        $sample = ($data['lab_sample_id'] ?? null)
            ? LabSample::where('lab_batch_id', $batch->id)->find($data['lab_sample_id'])
            : null;

        $test = $testing->open($batch, $sample, array_filter([
            'remarks'   => $data['remarks'] ?? null,
            'tested_by' => $request->user()->id,
        ], fn ($v) => $v !== null));

        if ($test->results->isEmpty()) {
            return redirect()->back()->with(
                'error',
                "There is no standing specification for {$batch->subject_name}, so the test has no "
                .'parameters to fill in. Set one up first, or add readings to the test by hand.',
            )->with('opened_test', $test->id);
        }

        return redirect()->back()->with(
            'success',
            'Test opened with '.$test->results->count().' parameter'
            .($test->results->count() === 1 ? '' : 's').' to fill in.',
        );
    }

    /**
     * Write down the readings and judge them.
     *
     * Saved as a draft while the bench is still working, judged when it says
     * it is finished.
     */
    public function update(Request $request, LabTest $test, LabTesting $testing): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'readings'                 => ['present', 'array'],
            'readings.*.value_number'  => ['nullable', 'numeric'],
            'readings.*.value_text'    => ['nullable', 'string', 'max:255'],
            'remarks'                  => ['nullable', 'string', 'max:2000'],
            'complete'                 => ['boolean'],
        ]);

        if (array_key_exists('remarks', $data)) {
            $test->remarks = $data['remarks'];
        }

        $complete = (bool) ($data['complete'] ?? false);

        $test = $testing->record($test, $data['readings'], $request->user()->id, $complete);

        if (! $complete) {
            return redirect()->back()->with('success', 'Readings saved. The test is still open.');
        }

        $test->loadMissing('results', 'batch');

        $failed = $test->results->where('verdict', LabTest::FAIL);

        $message = match ($test->verdict) {
            LabTest::PASS => "Test passed. Batch {$test->batch?->batch_number} still needs releasing by somebody who may release it.",
            LabTest::FAIL => 'Test failed on '.$failed->pluck('parameter_name')->join(', ')
                .($testing->hasCriticalFailure($test) ? ' — critical.' : '.'),
            default => 'Test saved, but nothing could be judged: no reading had limits to judge it against.',
        };

        if ($test->verdict === LabTest::PASS) {
            $potency = $testing->applyPotency($test);

            if ($potency !== null) {
                $message .= " The material's assay is now {$potency}, so the recipes dose from this.";
            }
        }

        return redirect()->back()->with($test->verdict === LabTest::FAIL ? 'error' : 'success', $message);
    }

    /**
     * The supplier's own certificate.
     *
     * Kept as a test of its own, marked as theirs, so what they claimed can be
     * set beside what we find. It arrives finished, so it is judged on the way
     * in — against our specification, not theirs.
     */
    public function storeVendorCoa(Request $request, LabBatch $batch, LabTesting $testing): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'lab_name'     => ['nullable', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'received_on'  => ['nullable', 'date'],
            'remarks'      => ['nullable', 'string', 'max:2000'],
            'report'       => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp'],
            'readings'              => ['present', 'array'],
            'readings.*.value_number' => ['nullable', 'numeric'],
            'readings.*.value_text'   => ['nullable', 'string', 'max:255'],
        ]);

        $test = $testing->open($batch, null, array_filter([
            'origin'       => LabTest::VENDOR_COA,
            'lab_name'     => $data['lab_name'] ?? $batch->vendor_name,
            'reference_no' => $data['reference_no'] ?? null,
            'received_on'  => $data['received_on'] ?? null,
            'remarks'      => $data['remarks'] ?? null,
        ], fn ($v) => $v !== null));

        $this->attachReport($request, $test);

        // The readings arrive keyed by parameter name: the form is filled in
        // from the certificate before any row exists to key them by.
        $byName = [];

        foreach ($test->results as $result) {
            if (array_key_exists($result->parameter_name, $data['readings'])) {
                $byName[$result->id] = $data['readings'][$result->parameter_name];
            }
        }

        $test = $testing->record($test, $byName, $request->user()->id, true);

        return redirect()->back()->with(
            'success',
            "Supplier's certificate recorded. It is their claim, not our finding — "
            .'the comparison on this batch shows both.',
        );
    }

    /** A sample sent out to a laboratory of somebody else's. */
    public function storeThirdParty(Request $request, LabBatch $batch, LabTesting $testing): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'lab_name'      => ['required', 'string', 'max:255'],
            'lab_sample_id' => ['nullable', 'integer', 'exists:lab_samples,id'],
            'reference_no'  => ['nullable', 'string', 'max:100'],
            'sent_on'       => ['nullable', 'date'],
            'cost'          => ['nullable', 'numeric', 'min:0'],
            'remarks'       => ['nullable', 'string', 'max:2000'],
        ]);

        $sample = ($data['lab_sample_id'] ?? null)
            ? LabSample::where('lab_batch_id', $batch->id)->find($data['lab_sample_id'])
            : null;

        $test = $testing->open($batch, $sample, array_filter([
            'origin'       => LabTest::THIRD_PARTY,
            'lab_name'     => $data['lab_name'],
            'reference_no' => $data['reference_no'] ?? null,
            'sent_on'      => $data['sent_on'] ?? now()->toDateString(),
            'cost'         => $data['cost'] ?? null,
            'remarks'      => $data['remarks'] ?? null,
            'status'       => 'in_progress',
        ], fn ($v) => $v !== null));

        return redirect()->back()->with(
            'success',
            "Sent to {$test->lab_name}. Fill the readings in when their report comes back.",
        );
    }

    /** Attach the report that came back, or the certificate itself. */
    public function uploadReport(Request $request, LabTest $test): RedirectResponse
    {
        $this->authorise($request);

        $request->validate([
            'report'      => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp'],
            'received_on' => ['nullable', 'date'],
        ]);

        $this->attachReport($request, $test);

        if ($request->filled('received_on')) {
            $test->received_on = $request->input('received_on');
        }

        $test->save();

        return redirect()->back()->with('success', 'Report attached.');
    }

    /** The paperwork itself, for whoever asks to see it. */
    public function report(Request $request, LabTest $test): StreamedResponse
    {
        abort_unless(LabBatchController::canView($request->user()), 403);
        abort_if(! $test->report_file, 404);
        abort_if(! Storage::disk('local')->exists($test->report_file), 404);

        return Storage::disk('local')->response(
            $test->report_file,
            $test->report_name ?: 'report',
        );
    }

    private function attachReport(Request $request, LabTest $test): void
    {
        $file = $request->file('report');

        if (! $file) {
            return;
        }

        // The old one goes: a replaced report nobody can reach is just a file
        // sitting on the disk for ever.
        if ($test->report_file && Storage::disk('local')->exists($test->report_file)) {
            Storage::disk('local')->delete($test->report_file);
        }

        $test->report_file = $file->store("lab-reports/{$test->lab_batch_id}", 'local');
        $test->report_name = $file->getClientOriginalName();
        $test->save();
    }

    /** Measure something the specification does not ask for. */
    public function addReading(Request $request, LabTest $test, LabTesting $testing): RedirectResponse
    {
        $this->authorise($request);

        $data = $request->validate([
            'parameter' => ['required'],
        ]);

        $result = $testing->addReading($test, $data['parameter']);

        return redirect()->back()->with('success', "Added {$result->parameter_name} to the test.");
    }

    public function destroy(Request $request, LabTest $test): RedirectResponse
    {
        $this->authorise($request);

        $test->delete();

        return redirect()->back()->with('success', 'Test removed.');
    }

    /** B-2412-0007 / 1, / 2 — the batch number with the draw on the end. */
    private function nextSampleCode(LabBatch $batch): string
    {
        return $batch->batch_number.' / '.($batch->samples()->count() + 1);
    }
}
